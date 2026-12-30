<?php

declare(strict_types=1);

namespace App\Actions\Prospecting;

use App\Enums\ProspectEmailStatus;
use App\Enums\ProspectStatus;
use App\Enums\SequenceCancelReason;
use App\Mail\ProspectOutreachMail;
use App\Models\ProspectEmail;
use App\Models\SuppressionListEntry;
use App\Services\Prospecting\EmailSendWindowService;
use App\Services\Prospecting\EmailVerificationGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Re-sends one outage email (same row, same step) through the brevo_backlog mailer,
 * stores the provider Message-ID, stamps reprocessed_at and reopens a sequence that
 * the engagement timeout closed as no_engagement while the email was never delivered.
 */
class SendOutageReprocessEmailAction
{
    public function __construct(
        private readonly PersonalizeProspectEmailAction $personalize,
        private readonly EmailSendWindowService $sendWindow,
        private readonly ScheduleNextEmailAction $scheduleNextEmail,
        private readonly EmailVerificationGate $verificationGate,
    ) {}

    public function execute(ProspectEmail $email): bool
    {
        $email->refresh()->load(['prospect.category', 'template', 'sequence']);
        $prospect = $email->prospect;

        if ($email->reprocessed_at !== null
            || ! in_array($email->status, [ProspectEmailStatus::Sent, ProspectEmailStatus::Pending], true)
            || $prospect->stopsFollowUpEmails()
            || $prospect->hasReplied()
            || $prospect->isStepDisabled((int) $email->step)
            || SuppressionListEntry::query()->where('email', strtolower((string) $prospect->email))->exists()) {
            return false;
        }

        if (! $this->verificationGate->allowsProspectSend((string) $prospect->email, (int) $email->step)) {
            return false;
        }

        $mailer = (string) config('prospecting.outage_reprocess.mailer', 'brevo_backlog');

        try {
            $rendered = $this->rendered($email);

            $mailable = (new ProspectOutreachMail(
                prospectEmail: $email,
                subjectLine: $rendered['subject'],
                htmlBody: $rendered['body_html'],
                textBody: $rendered['body_text'],
            ))->from(
                (string) config('prospecting.outage_reprocess.from_address'),
                config('prospecting.outage_reprocess.from_name'),
            );

            $sent = Mail::mailer($mailer)
                ->to($prospect->email, $prospect->company_name)
                ->send($mailable);
        } catch (Throwable $exception) {
            Log::error('Outage reprocess send failed', [
                'prospect_email_id' => $email->id,
                'prospect_id' => $prospect->id,
                'step' => $email->step,
            ]);

            // The row keeps its status; it is retried on a later tick (after one hour).
            $email->update([
                'error_message' => SelectOutageReprocessEmailsAction::FAILED_MESSAGE,
                'last_attempt_at' => now(),
            ]);

            return false;
        }

        DB::transaction(function () use ($email, $rendered, $sent, $mailer, $prospect): void {
            $email->update([
                'status' => ProspectEmailStatus::Sent,
                'sent_at' => now(),
                'rendered_subject' => $rendered['subject'],
                'rendered_body_html' => $rendered['body_html'],
                'rendered_body_text' => $rendered['body_text'],
                'personalized_by_ai' => $rendered['personalized_by_ai'],
                'provider_message_id' => $sent?->getMessageId(),
                'error_message' => null,
                'send_attempts' => (int) $email->send_attempts + 1,
                'last_attempt_at' => now(),
                'reprocessed_at' => now(),
                'reprocess_mailer' => $mailer,
            ]);

            $sequence = $email->sequence;
            $changes = ['current_step' => max((int) $sequence->current_step, (int) $email->step)];

            if ($sequence->cancel_reason === SequenceCancelReason::NoEngagement) {
                $changes += ['cancelled_at' => null, 'cancel_reason' => null, 'completed_at' => null];

                if (in_array($prospect->status, [ProspectStatus::NoEngagement, ProspectStatus::SequenceCompleted], true)) {
                    $prospect->update(['status' => ProspectStatus::InSequence]);
                }
            }

            $sequence->update($changes);
        });

        $this->sendWindow->recordDomainSend((string) $prospect->email);
        $this->sendWindow->incrementDailyStat('sent_count');

        $this->scheduleNextEmail->afterSend($email->fresh(['prospect', 'sequence']));

        return true;
    }

    /**
     * Cohort A rows keep the exact content that was already rendered for them.
     *
     * @return array{subject: string, body_html: string, body_text: string, personalized_by_ai: bool}
     */
    private function rendered(ProspectEmail $email): array
    {
        if (filled($email->rendered_subject) && filled($email->rendered_body_html)) {
            return [
                'subject' => (string) $email->rendered_subject,
                'body_html' => (string) $email->rendered_body_html,
                'body_text' => filled($email->rendered_body_text)
                    ? (string) $email->rendered_body_text
                    : trim(strip_tags((string) $email->rendered_body_html)),
                'personalized_by_ai' => (bool) $email->personalized_by_ai,
            ];
        }

        $rendered = $this->personalize->execute($email);

        return [
            'subject' => (string) $rendered['subject'],
            'body_html' => (string) $rendered['body_html'],
            'body_text' => (string) $rendered['body_text'],
            'personalized_by_ai' => (bool) ($rendered['personalized_by_ai'] ?? false),
        ];
    }
}
