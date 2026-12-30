<?php

declare(strict_types=1);

namespace App\Actions\Prospecting;

use App\Enums\ProspectEmailStatus;
use App\Enums\ProspectStatus;
use App\Enums\SequenceCancelReason;
use App\Enums\SuppressionReason;
use App\Models\Prospect;
use App\Models\ProspectEmail;
use App\Services\Prospecting\EmailSendWindowService;

class HandleBrevoWebhookAction
{
    public function __construct(
        private readonly ScheduleNextEmailAction $scheduleNextEmail,
        private readonly CancelProspectSequenceAction $cancelSequence,
        private readonly EmailSendWindowService $sendWindowService,
    ) {}

    /**
     * Brevo message-ids arrive as "<id@domain>" while brevo_backlog sends store "id@domain";
     * compare them trimmed, without angle brackets and case-insensitively.
     */
    public static function normalizeMessageId(mixed $messageId): string
    {
        return strtolower(trim(trim((string) $messageId), '<>'));
    }

    /**
     * scan2, scan3 and scan4 share Brevo accounts, so this instance also receives events for
     * messages sent by its siblings. An event belongs here if its message-id matches a
     * provider_message_id stored by this instance. Older rows sent before the id was stored
     * still match by recipient, but only when that local send has no stored id.
     */
    public function belongsToThisApp(array $payload): bool
    {
        $messageId = self::normalizeMessageId($payload['message-id'] ?? $payload['messageId'] ?? '');

        if ($messageId === '' || $messageId === 'unknown') {
            return false;
        }

        if ($this->findByProviderMessageId($messageId) !== null) {
            return true;
        }

        $email = strtolower((string) ($payload['email'] ?? ''));

        if ($email === '') {
            return false;
        }

        return ProspectEmail::query()
            ->where('status', ProspectEmailStatus::Sent)
            ->where(function ($query): void {
                $query->whereNull('provider_message_id')
                    ->orWhere('provider_message_id', '');
            })
            ->whereHas('prospect', fn ($query) => $query->where('email', $email))
            ->exists();
    }

    public function findByProviderMessageId(string $messageId): ?ProspectEmail
    {
        $normalized = self::normalizeMessageId($messageId);

        if ($normalized === '' || $normalized === 'unknown') {
            return null;
        }

        // Normalized in PHP so the comparison behaves the same on MySQL and on SQLite (tests).
        $match = ProspectEmail::query()
            ->with('prospect')
            ->whereNotNull('provider_message_id')
            ->get()
            ->first(fn (ProspectEmail $email): bool => self::normalizeMessageId($email->provider_message_id) === $normalized);

        return $match instanceof ProspectEmail ? $match : null;
    }

    public function execute(string $event, array $payload): void
    {
        $email = strtolower((string) ($payload['email'] ?? ''));
        $matched = $this->findByProviderMessageId(
            (string) ($payload['message-id'] ?? $payload['messageId'] ?? ''),
        );

        if ($email === '' && $matched?->prospect !== null) {
            $email = strtolower((string) $matched->prospect->email);
        }

        if ($email === '') {
            return;
        }

        $prospect = $matched?->prospect ?? Prospect::query()->where('email', $email)->first();

        if ($prospect === null) {
            return;
        }

        match ($event) {
            'opened', 'unique_opened' => $this->handleOpened($prospect, $payload, $matched),
            'click', 'unique_click' => $this->handleClicked($prospect, $payload, $matched),
            'hard_bounce', 'soft_bounce', 'blocked' => $this->handleBounce($prospect),
            'spam', 'complaint' => $this->handleComplaint($prospect),
            'unsubscribed' => $this->handleUnsubscribe($prospect),
            default => null,
        };
    }

    private function handleOpened(Prospect $prospect, array $payload, ?ProspectEmail $matched = null): void
    {
        $prospectEmail = $matched
            ?? $this->findLatestSentEmail($prospect, 2)
            ?? $this->findLatestSentEmail($prospect, 1);

        if ($prospectEmail === null || $prospectEmail->opened_at !== null) {
            return;
        }

        // Follow-up steps are scheduled automatically on send; opens only record analytics.
        $prospectEmail->update(['opened_at' => now()]);
    }

    private function handleClicked(Prospect $prospect, array $payload, ?ProspectEmail $matched = null): void
    {
        $prospectEmail = $matched
            ?? $this->findLatestSentEmail($prospect, 2)
            ?? $this->findLatestSentEmail($prospect, 1);

        if ($prospectEmail === null) {
            return;
        }

        $updates = [];

        if ($prospectEmail->clicked_at === null) {
            $updates['clicked_at'] = now();
        }

        if ($prospectEmail->step === 1 && $prospectEmail->opened_at === null) {
            $updates['opened_at'] = now();
        }

        if ($updates !== []) {
            // Follow-up steps are scheduled automatically on send; clicks only record analytics.
            $prospectEmail->update($updates);
        }
    }

    private function handleBounce(Prospect $prospect): void
    {
        $prospect->increment('bounce_count');

        $this->cancelSequence->addToSuppressionList($prospect->email, SuppressionReason::Bounce);
        $this->cancelSequence->execute(
            $prospect,
            SequenceCancelReason::Bounce,
            ProspectStatus::Bounced,
        );

        $this->sendWindowService->incrementDailyStat('bounced_count');
    }

    private function handleComplaint(Prospect $prospect): void
    {
        $this->cancelSequence->addToSuppressionList($prospect->email, SuppressionReason::Complaint);
        $this->cancelSequence->execute(
            $prospect,
            SequenceCancelReason::Complaint,
            ProspectStatus::Unsubscribed,
        );

        $prospect->update(['unsubscribed_at' => now()]);
        $this->sendWindowService->incrementDailyStat('complaint_count');
    }

    private function handleUnsubscribe(Prospect $prospect): void
    {
        $this->cancelSequence->addToSuppressionList($prospect->email, SuppressionReason::Unsubscribe);
        $this->cancelSequence->execute(
            $prospect,
            SequenceCancelReason::Unsubscribe,
            ProspectStatus::Unsubscribed,
        );

        $prospect->update(['unsubscribed_at' => now()]);
    }

    private function findLatestSentEmail(Prospect $prospect, int $step): ?ProspectEmail
    {
        return ProspectEmail::query()
            ->where('prospect_id', $prospect->id)
            ->where('step', $step)
            ->where('status', ProspectEmailStatus::Sent)
            ->latest('sent_at')
            ->first();
    }
}
