<?php

declare(strict_types=1);

namespace App\Actions\Prospecting;

use App\DataTransferObjects\BacklogCandidate;
use App\Enums\ProspectEmailStatus;
use App\Mail\ProspectOutreachMail;
use App\Models\EmailTemplate;
use App\Models\Prospect;
use App\Models\ProspectEmail;
use App\Models\ProspectSequence;
use App\Models\SuppressionListEntry;
use App\Support\HardBounceDetector;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Sends one backlog step through the dedicated brevo_backlog mailer. It skips the
 * normal flow's isContactable() NoEngagement block on purpose, keeps the sequence
 * closed, and never touches daily_email_stats.
 */
class SendBacklogEmailAction
{
    public function __construct(
        private readonly PersonalizeProspectEmailAction $personalize,
        private readonly RecordHardBounceAction $recordHardBounce,
    ) {}

    public function execute(BacklogCandidate $candidate): bool
    {
        $prospect = Prospect::query()->with('category')->find($candidate->prospectId);
        $sequence = ProspectSequence::query()->find($candidate->sequenceId);

        if ($prospect === null || $sequence === null || $prospect->isStepDisabled($candidate->step) || $prospect->stopsFollowUpEmails()) {
            return false;
        }

        if (SuppressionListEntry::query()->where('email', strtolower((string) $prospect->email))->exists()) {
            return false;
        }

        $alreadySent = ProspectEmail::query()
            ->where('prospect_sequence_id', $sequence->id)
            ->where('step', $candidate->step)
            ->where('status', ProspectEmailStatus::Sent->value)
            ->exists();

        if ($alreadySent) {
            return false;
        }

        $template = EmailTemplate::query()
            ->where('step', $candidate->step)
            ->where('is_active', true)
            ->first();

        if ($template === null) {
            return false;
        }

        $email = $this->emailRow($candidate, $prospect, $sequence, $template);

        try {
            $rendered = $this->personalize->personalize($prospect, $template, $candidate->step);

            $mailable = (new ProspectOutreachMail(
                prospectEmail: $email,
                subjectLine: $rendered['subject'],
                htmlBody: $rendered['body_html'],
                textBody: $rendered['body_text'],
            ))->from(
                (string) config('prospecting.backlog_rescue.from_address'),
                config('prospecting.backlog_rescue.from_name'),
            );

            Mail::mailer((string) config('prospecting.backlog_rescue.mailer', 'brevo_backlog'))
                ->to($prospect->email, $prospect->company_name)
                ->send($mailable);
        } catch (Throwable $exception) {
            if (HardBounceDetector::matches($exception)) {
                Log::warning('Backlog rescue hard bounce', [
                    'prospect_id' => $prospect->id,
                    'step' => $candidate->step,
                ]);

                $this->recordHardBounce->execute($prospect);

                return false;
            }

            Log::error('Backlog rescue send failed', [
                'prospect_id' => $prospect->id,
                'step' => $candidate->step,
            ]);

            $email->fill([
                'status' => ProspectEmailStatus::Failed,
                'error_message' => SelectBacklogProspectsAction::FAILED_MESSAGE,
                'send_attempts' => (int) $email->send_attempts + 1,
                'last_attempt_at' => now(),
            ])->save();

            return false;
        }

        $email->fill([
            'status' => ProspectEmailStatus::Sent,
            'sent_at' => now(),
            'rendered_subject' => $rendered['subject'],
            'rendered_body_html' => $rendered['body_html'],
            'rendered_body_text' => $rendered['body_text'],
            'personalized_by_ai' => $rendered['personalized_by_ai'],
            'error_message' => null,
        ])->save();

        $sequence->update(['current_step' => $candidate->step]);

        return true;
    }

    /**
     * Reuses a residual pending row for the same sequence and step so no duplicate is created.
     */
    private function emailRow(BacklogCandidate $candidate, Prospect $prospect, ProspectSequence $sequence, EmailTemplate $template): ProspectEmail
    {
        $existing = ProspectEmail::query()
            ->where('prospect_sequence_id', $sequence->id)
            ->where('step', $candidate->step)
            ->where('status', ProspectEmailStatus::Pending->value)
            ->first();

        if ($existing !== null) {
            $existing->email_template_id = $template->id;

            return $existing;
        }

        return new ProspectEmail([
            'prospect_id' => $prospect->id,
            'prospect_sequence_id' => $sequence->id,
            'email_template_id' => $template->id,
            'step' => $candidate->step,
            'scheduled_at' => now(),
            'status' => ProspectEmailStatus::Pending,
        ]);
    }
}
