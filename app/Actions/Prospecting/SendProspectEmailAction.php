<?php

declare(strict_types=1);

namespace App\Actions\Prospecting;

use App\Enums\EmailQuality;
use App\Enums\ProspectEmailStatus;
use App\Exceptions\MailRushRateLimited;
use App\Mail\ProspectOutreachMail;
use App\Models\ProspectEmail;
use App\Models\SuppressionListEntry;
use App\Services\Mail\OutboundMailer;
use App\Services\Prospecting\EmailSendWindowService;
use App\Services\Prospecting\EmailVerificationGate;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendProspectEmailAction
{
    public const SEND_FAILED_MESSAGE = 'Send failed';

    public const MAX_EXTRA_ATTEMPTS = 2;

    public function __construct(
        private readonly PersonalizeProspectEmailAction $personalizeProspectEmail,
        private readonly EmailSendWindowService $sendWindowService,
        private readonly OutboundMailer $outboundMailer,
        private readonly ScheduleNextEmailAction $scheduleNextEmail,
        private readonly EmailVerificationGate $verificationGate,
    ) {}

    public function execute(ProspectEmail $prospectEmail): bool
    {
        $prospectEmail->refresh()->load(['prospect.category', 'template', 'sequence']);

        if ($prospectEmail->status !== ProspectEmailStatus::Pending) {
            return false;
        }

        $prospect = $prospectEmail->prospect;

        if ($prospect->isStepDisabled((int) $prospectEmail->step)) {
            $prospectEmail->update([
                'status' => ProspectEmailStatus::Skipped,
                'error_message' => SetProspectEmailStepAction::DISABLED_MESSAGE,
            ]);

            return false;
        }

        if ($prospectEmail->sequence === null || ! $prospectEmail->sequence->isActive()) {
            $prospectEmail->update([
                'status' => ProspectEmailStatus::Skipped,
                'error_message' => 'Sequence not active',
            ]);

            return false;
        }

        if ((int) $prospectEmail->step >= 2 && $prospect->email_quality === EmailQuality::Low) {
            $prospectEmail->update([
                'status' => ProspectEmailStatus::Skipped,
                'error_message' => 'Low email quality',
            ]);

            return false;
        }

        if (! $prospect->isContactable()) {
            $prospectEmail->update([
                'status' => ProspectEmailStatus::Skipped,
                'error_message' => 'Prospect not contactable',
            ]);

            return false;
        }

        if (SuppressionListEntry::query()->where('email', strtolower((string) $prospect->email))->exists()) {
            $prospectEmail->update([
                'status' => ProspectEmailStatus::Skipped,
                'error_message' => 'Email suppressed',
            ]);

            return false;
        }

        if (! $this->verificationGate->allowsProspectSend((string) $prospect->email, (int) $prospectEmail->step)) {
            return false;
        }

        if (! $this->sendWindowService->canSendMoreToday()) {
            return false;
        }

        if (! $this->sendWindowService->canSendToDomain($prospect->email)) {
            $prospectEmail->update([
                'status' => ProspectEmailStatus::Skipped,
                'error_message' => 'Domain daily limit reached',
            ]);

            return false;
        }

        $rendered = $this->personalizeProspectEmail->execute($prospectEmail);

        try {
            $mailable = new ProspectOutreachMail(
                prospectEmail: $prospectEmail,
                subjectLine: $rendered['subject'],
                htmlBody: $rendered['body_html'],
                textBody: $rendered['body_text'],
            );

            $messageId = $this->outboundMailer->send(
                mailable: $mailable,
                toEmail: $prospect->email,
                toName: $prospect->company_name,
                subject: $rendered['subject'],
                html: $rendered['body_html'],
                text: $rendered['body_text'],
                idempotencyKey: $this->idempotencyKey($prospectEmail),
            );

            $prospectEmail->update([
                'status' => ProspectEmailStatus::Sent,
                'sent_at' => now(),
                'rendered_subject' => $rendered['subject'],
                'rendered_body_html' => $rendered['body_html'],
                'rendered_body_text' => $rendered['body_text'],
                'personalized_by_ai' => $rendered['personalized_by_ai'],
                'provider_message_id' => $messageId,
                'error_message' => null,
            ]);

            $prospectEmail->sequence->update(['current_step' => $prospectEmail->step]);

            $this->sendWindowService->recordDomainSend($prospect->email);
            $this->sendWindowService->incrementDailyStat('sent_count');

            $this->scheduleNextEmail->afterSend($prospectEmail->fresh(['prospect', 'sequence']));

            return true;
        } catch (MailRushRateLimited $exception) {
            Log::warning('MailRush rate limit reached', [
                'prospect_email_id' => $prospectEmail->id,
                'retry_after_seconds' => $exception->retryAfterSeconds,
            ]);

            throw $exception;
        } catch (Throwable $exception) {
            Log::error('Prospect email send failed', [
                'prospect_email_id' => $prospectEmail->id,
                'prospect_id' => $prospect->id,
                'step' => $prospectEmail->step,
            ]);

            $attempts = (int) $prospectEmail->send_attempts + 1;

            if ($attempts <= self::MAX_EXTRA_ATTEMPTS) {
                $prospectEmail->update([
                    'status' => ProspectEmailStatus::Pending,
                    'scheduled_at' => now()->addHour(),
                    'send_attempts' => $attempts,
                    'last_attempt_at' => now(),
                    'error_message' => self::SEND_FAILED_MESSAGE,
                ]);

                return false;
            }

            $prospectEmail->update([
                'status' => ProspectEmailStatus::Failed,
                'send_attempts' => $attempts,
                'last_attempt_at' => now(),
                'error_message' => self::SEND_FAILED_MESSAGE,
            ]);

            $this->sendWindowService->incrementDailyStat('failed_count');

            return false;
        }
    }

    private function idempotencyKey(ProspectEmail $prospectEmail): string
    {
        $attempt = (int) $prospectEmail->send_attempts;

        if ($attempt === 0) {
            return 'prospect-email-'.$prospectEmail->id;
        }

        return 'prospect-email-'.$prospectEmail->id.'-retry-'.$attempt;
    }
}
