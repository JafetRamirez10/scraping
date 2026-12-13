<?php

declare(strict_types=1);

namespace App\Actions\Prospecting;

use App\Enums\ProspectEmailStatus;
use App\Enums\ProspectStatus;
use App\Enums\SequenceCancelReason;
use App\Models\ProspectEmail;
use App\Models\SuppressionListEntry;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Picks the emails hit by the c1e24d001 credit outage:
 *  - Cohort A: rows marked sent in [since, until] that Brevo never delivered (no open/click/reply).
 *  - Cohort B: pending rows scheduled from pending_since on (only the ones already due are sendable).
 * Rows already re-sent (reprocessed_at) never come back, which makes the reprocess idempotent.
 */
class SelectOutageReprocessEmailsAction
{
    public const FAILED_MESSAGE = 'Outage reprocess send failed';

    /**
     * @return array{cohort_a: Collection<int, ProspectEmail>, cohort_b: Collection<int, ProspectEmail>, cohort_b_due: Collection<int, ProspectEmail>, excluded_a: array<string, int>, excluded_b: array<string, int>, raw_a: int, raw_b: int}
     */
    public function execute(?CarbonInterface $since = null, ?CarbonInterface $until = null, ?CarbonInterface $pendingSince = null): array
    {
        $since ??= Carbon::parse((string) config('prospecting.outage_reprocess.sent_since', '2026-12-08 00:00:00'));
        $until ??= Carbon::parse((string) config('prospecting.outage_reprocess.sent_until', '2026-12-12 23:59:59'));
        $pendingSince ??= Carbon::parse((string) config('prospecting.outage_reprocess.pending_since', '2026-12-13 00:00:00'));

        $rawA = ProspectEmail::query()
            ->with(['prospect', 'sequence', 'template'])
            ->where('status', ProspectEmailStatus::Sent->value)
            ->whereNull('reprocessed_at')
            ->whereBetween('sent_at', [$since, $until])
            ->orderBy('sent_at')
            ->orderBy('id')
            ->get();

        $rawB = ProspectEmail::query()
            ->with(['prospect', 'sequence', 'template'])
            ->where('status', ProspectEmailStatus::Pending->value)
            ->whereNull('reprocessed_at')
            ->where('scheduled_at', '>=', $pendingSince)
            ->orderBy('scheduled_at')
            ->orderBy('id')
            ->get();

        $emails = $rawA->merge($rawB)
            ->map(fn (ProspectEmail $email): string => strtolower((string) $email->prospect?->email))
            ->filter()
            ->unique()
            ->values();

        $suppressed = $emails->chunk(500)
            ->flatMap(fn (Collection $chunk) => SuppressionListEntry::query()->whereIn('email', $chunk->all())->pluck('email'))
            ->map(fn ($email): string => strtolower((string) $email))
            ->flip();

        $excludedA = [];
        $cohortA = $rawA->filter(function (ProspectEmail $email) use ($suppressed, &$excludedA): bool {
            $reason = $this->exclusionReason($email, $suppressed, true);

            if ($reason !== null) {
                $excludedA[$reason] = ($excludedA[$reason] ?? 0) + 1;
            }

            return $reason === null;
        })->values();

        $excludedB = [];
        $cohortB = $rawB->filter(function (ProspectEmail $email) use ($suppressed, &$excludedB): bool {
            $reason = $this->exclusionReason($email, $suppressed, false);

            if ($reason !== null) {
                $excludedB[$reason] = ($excludedB[$reason] ?? 0) + 1;
            }

            return $reason === null;
        })->values();

        ksort($excludedA);
        ksort($excludedB);

        return [
            'cohort_a' => $cohortA,
            'cohort_b' => $cohortB,
            'cohort_b_due' => $cohortB->filter(fn (ProspectEmail $email): bool => $email->scheduled_at !== null && $email->scheduled_at->lte(now()))->values(),
            'excluded_a' => $excludedA,
            'excluded_b' => $excludedB,
            'raw_a' => $rawA->count(),
            'raw_b' => $rawB->count(),
        ];
    }

    /**
     * @param  Collection<string, int>  $suppressed
     */
    public function exclusionReason(ProspectEmail $email, Collection $suppressed, bool $cohortA): ?string
    {
        $prospect = $email->prospect;
        $sequence = $email->sequence;

        if ($prospect === null || $sequence === null) {
            return 'missing_prospect_or_sequence';
        }

        if ($suppressed->has(strtolower((string) $prospect->email))) {
            return 'suppressed';
        }

        if (in_array($prospect->status, [ProspectStatus::Bounced, ProspectStatus::Unsubscribed, ProspectStatus::Invalid], true)
            || $prospect->unsubscribed_at !== null
            || (int) $prospect->bounce_count > 0) {
            return 'prospect_bounced_unsubscribed_invalid';
        }

        if ($prospect->outcome !== null) {
            return 'prospect_outcome_set';
        }

        if ($email->replied_at !== null || $email->opened_at !== null || $email->clicked_at !== null) {
            return 'already_engaged';
        }

        if ($sequence->cancel_reason !== null && $sequence->cancel_reason !== SequenceCancelReason::NoEngagement) {
            return 'sequence_cancelled_'.$sequence->cancel_reason->value;
        }

        if ($prospect->isStepDisabled((int) $email->step)) {
            return 'step_disabled';
        }

        if ($email->template === null) {
            return 'missing_template';
        }

        if ($cohortA && $sequence->emails()->where('step', '>', $email->step)->where('status', ProspectEmailStatus::Sent->value)->exists()) {
            return 'later_step_already_sent';
        }

        if ($email->error_message === self::FAILED_MESSAGE
            && $email->last_attempt_at !== null
            && $email->last_attempt_at->gt(now()->subHour())) {
            return 'recent_failure_retry_later';
        }

        return null;
    }
}
