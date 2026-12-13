<?php

declare(strict_types=1);

namespace App\Actions\Prospecting;

use App\DataTransferObjects\BacklogCandidate;
use App\Enums\ProspectEmailStatus;
use App\Enums\SequenceCancelReason;
use App\Models\EmailTemplate;
use App\Models\ProspectSequence;
use App\Models\SuppressionListEntry;
use Illuminate\Support\Collection;

/**
 * Finds sequences closed as no_engagement that can safely receive their next step
 * (2, then 3) through the backlog rescue. Read-only: never mutates anything.
 */
class SelectBacklogProspectsAction
{
    public const STOP_OUTCOMES = ['replied', 'meeting_requested', 'meeting_held', 'hired', 'not_interested'];

    public const BLOCKED_STATUSES = ['bounced', 'unsubscribed', 'invalid'];

    public const ALLOWED_QUALITIES = ['high', 'medium'];

    public const FAILED_MESSAGE = 'Backlog send failed';

    /**
     * All eligible candidates sorted by priority, ignoring the age limit
     * (callers filter by ageDays so dry runs can report what the limit excludes).
     *
     * @return Collection<int, BacklogCandidate>
     */
    public function execute(): Collection
    {
        $activeSteps = EmailTemplate::query()
            ->where('is_active', true)
            ->whereIn('step', [2, 3])
            ->pluck('step')
            ->map(fn ($step): int => (int) $step)
            ->unique()
            ->all();

        $step3GapDays = (int) config('prospecting.sequence.step3_schedule_days_after_step2', 15);
        $now = now();
        $candidates = collect();

        ProspectSequence::query()
            ->where('cancel_reason', SequenceCancelReason::NoEngagement->value)
            ->whereHas('prospect', function ($query): void {
                $query->whereNotIn('status', self::BLOCKED_STATUSES)
                    ->whereNull('unsubscribed_at')
                    ->where('bounce_count', 0)
                    ->whereIn('email_quality', self::ALLOWED_QUALITIES)
                    ->where(fn ($outcome) => $outcome->whereNull('outcome')->orWhereNotIn('outcome', self::STOP_OUTCOMES))
                    ->whereNotIn('email', SuppressionListEntry::query()->select('email'));
            })
            ->whereDoesntHave('emails', function ($query): void {
                $query->where(fn ($inner) => $inner
                    ->where('status', ProspectEmailStatus::Bounced->value)
                    ->orWhereNotNull('replied_at'));
            })
            ->with([
                'prospect:id,email,email_quality,disable_step_1,disable_step_2,disable_step_3',
                'emails:id,prospect_sequence_id,step,status,sent_at,error_message',
            ])
            ->chunkById(500, function (Collection $sequences) use ($activeSteps, $step3GapDays, $now, $candidates): void {
                foreach ($sequences as $sequence) {
                    $candidate = $this->candidateFor($sequence, $activeSteps, $step3GapDays, $now);

                    if ($candidate !== null) {
                        $candidates->push($candidate);
                    }
                }
            });

        return $candidates
            ->sort(fn (BacklogCandidate $a, BacklogCandidate $b): int => [$a->qualityRank(), -$a->lastSentAt->getTimestamp(), $a->step, $a->sequenceId]
                <=> [$b->qualityRank(), -$b->lastSentAt->getTimestamp(), $b->step, $b->sequenceId])
            ->values();
    }

    /**
     * @param  array<int, int>  $activeSteps
     */
    private function candidateFor(ProspectSequence $sequence, array $activeSteps, int $step3GapDays, \Carbon\CarbonInterface $now): ?BacklogCandidate
    {
        $prospect = $sequence->prospect;

        if ($prospect === null) {
            return null;
        }

        $sent = $sequence->emails
            ->filter(fn ($email): bool => $email->status === ProspectEmailStatus::Sent && $email->sent_at !== null)
            ->keyBy(fn ($email): int => (int) $email->step);

        if (! $sent->has(1)) {
            return null;
        }

        $step = match (true) {
            ! $sent->has(2) => 2,
            ! $sent->has(3) => 3,
            default => null,
        };

        if ($step === null || ! in_array($step, $activeSteps, true) || $prospect->isStepDisabled($step)) {
            return null;
        }

        if ($step === 3 && $sent->get(2)->sent_at->gt($now->copy()->subDays($step3GapDays))) {
            return null;
        }

        $alreadyFailed = $sequence->emails->contains(fn ($email): bool => (int) $email->step === $step
            && $email->status === ProspectEmailStatus::Failed
            && $email->error_message === self::FAILED_MESSAGE);

        if ($alreadyFailed) {
            return null;
        }

        $pending = $sequence->emails->first(fn ($email): bool => (int) $email->step === $step
            && $email->status === ProspectEmailStatus::Pending);

        $lastSentAt = $sent->max('sent_at');

        return new BacklogCandidate(
            sequenceId: (int) $sequence->id,
            prospectId: (int) $prospect->id,
            email: (string) $prospect->email,
            quality: (string) ($prospect->email_quality?->value ?? $prospect->email_quality),
            step: $step,
            lastSentAt: $lastSentAt,
            ageDays: (int) floor($lastSentAt->diffInDays($now, true)),
            pendingEmailId: $pending?->id,
        );
    }
}
