<?php

declare(strict_types=1);

namespace App\Actions\Prospecting;

use App\Enums\ProspectEmailStatus;
use App\Enums\ProspectOutcome;
use App\Enums\ProspectStatus;
use App\Enums\SequenceCancelReason;
use App\Models\EmailTemplate;
use App\Models\Prospect;
use App\Models\ProspectEmail;
use App\Models\ProspectSequence;
use Illuminate\Support\Collection;

class CloseSequencesWithoutNextStepAction
{
    public function __construct(
        private readonly CancelProspectSequenceAction $cancelSequence,
    ) {}

    public function close(Prospect $prospect): void
    {
        $prospectStatus = $prospect->status === ProspectStatus::InSequence
            ? ProspectStatus::SequenceCompleted
            : null;

        $this->cancelSequence->execute(
            $prospect,
            SequenceCancelReason::NoNextStep,
            $prospectStatus,
        );
    }

    public function nextStepIsUnavailable(int $nextStep): bool
    {
        $template = EmailTemplate::query()->where('step', $nextStep)->first();

        return $template === null || ! $template->is_active;
    }

    /**
     * @return array{
     *     dry_run: bool,
     *     exclude_engagement_window: bool,
     *     exclude_replied: bool,
     *     active_without_pending: int,
     *     eligible: int,
     *     closed: int,
     *     excluded: int,
     *     by_step: array<int, int>,
     *     categories: array<string, int>
     * }
     */
    public function backfill(
        bool $dryRun,
        bool $excludeEngagementWindow = false,
        bool $excludeReplied = false,
    ): array {
        $byStep = [1 => 0, 2 => 0, 3 => 0];
        $categories = [
            'last_step_sent' => 0,
            'next_step_unavailable' => 0,
            'inside_engagement_window' => 0,
            'outcome_replied' => 0,
            'step_skipped' => 0,
            'prospect_invalid' => 0,
            'other' => 0,
        ];
        $activeWithoutPending = 0;
        $eligible = 0;
        $closed = 0;
        $excluded = 0;

        ProspectSequence::query()
            ->whereNull('completed_at')
            ->whereNull('cancelled_at')
            ->with(['prospect', 'emails'])
            ->orderBy('id')
            ->chunkById(200, function (Collection $sequences) use (
                $dryRun,
                $excludeEngagementWindow,
                $excludeReplied,
                &$byStep,
                &$categories,
                &$activeWithoutPending,
                &$eligible,
                &$closed,
                &$excluded,
            ): void {
                foreach ($sequences as $sequence) {
                    if (! $this->hasNoPendingEmail($sequence)) {
                        continue;
                    }

                    $activeWithoutPending++;
                    $classification = $this->classify($sequence);

                    $step = (int) $sequence->current_step;
                    $byStep[$step] = ($byStep[$step] ?? 0) + 1;

                    foreach ($classification['categories'] as $category) {
                        $categories[$category] = ($categories[$category] ?? 0) + 1;
                    }

                    if (! $classification['closable']) {
                        continue;
                    }

                    $skip = ($excludeEngagementWindow && $classification['inside_engagement_window'])
                        || ($excludeReplied && $classification['outcome_replied']);

                    if ($skip) {
                        $excluded++;

                        continue;
                    }

                    $eligible++;

                    if ($dryRun || $sequence->prospect === null) {
                        continue;
                    }

                    $this->close($sequence->prospect);
                    $closed++;
                }
            });

        ksort($byStep);

        return [
            'dry_run' => $dryRun,
            'exclude_engagement_window' => $excludeEngagementWindow,
            'exclude_replied' => $excludeReplied,
            'active_without_pending' => $activeWithoutPending,
            'eligible' => $eligible,
            'closed' => $closed,
            'excluded' => $excluded,
            'by_step' => $byStep,
            'categories' => $categories,
        ];
    }

    public function isClosable(ProspectSequence $sequence): bool
    {
        return $this->classify($sequence)['closable'];
    }

    /**
     * @return array{
     *     closable: bool,
     *     inside_engagement_window: bool,
     *     outcome_replied: bool,
     *     categories: array<int, string>
     * }
     */
    public function classify(ProspectSequence $sequence): array
    {
        $sequence->loadMissing(['prospect', 'emails']);

        $insideWindow = $this->isInsideEngagementWindow($sequence);
        $outcomeReplied = $sequence->prospect?->outcome === ProspectOutcome::Replied;
        $categories = [];

        if ($insideWindow) {
            $categories[] = 'inside_engagement_window';
        }

        if ($outcomeReplied) {
            $categories[] = 'outcome_replied';
        }

        if ($sequence->prospect?->status === ProspectStatus::Invalid) {
            $categories[] = 'prospect_invalid';
        }

        if ($sequence->emails->contains(
            fn (ProspectEmail $email): bool => $email->status === ProspectEmailStatus::Skipped,
        )) {
            $categories[] = 'step_skipped';
        }

        $closable = false;

        if ($sequence->isActive() && $this->hasNoPendingEmail($sequence)) {
            $latestSent = $this->latestSentEmail($sequence);

            if ($latestSent !== null) {
                $step = (int) $latestSent->step;
                $lastConfiguredStep = (int) EmailTemplate::query()->max('step');
                $nextStep = $step + 1;
                $nextEmailExists = $sequence->emails->contains(
                    fn (ProspectEmail $email): bool => (int) $email->step === $nextStep,
                );

                if ($lastConfiguredStep > 0 && $step >= $lastConfiguredStep) {
                    $categories[] = 'last_step_sent';
                    $closable = true;
                } elseif (! $nextEmailExists
                    && $this->hasAdvancedPast($latestSent)
                    && $this->nextStepIsUnavailable($nextStep)
                ) {
                    $categories[] = 'next_step_unavailable';
                    $closable = true;
                }
            }
        }

        if ($categories === []) {
            $categories[] = 'other';
        }

        return [
            'closable' => $closable,
            'inside_engagement_window' => $insideWindow,
            'outcome_replied' => $outcomeReplied,
            'categories' => array_values(array_unique($categories)),
        ];
    }

    private function hasNoPendingEmail(ProspectSequence $sequence): bool
    {
        $sequence->loadMissing('emails');

        return ! $sequence->emails->contains(
            fn (ProspectEmail $email): bool => $email->status === ProspectEmailStatus::Pending,
        );
    }

    private function latestSentEmail(ProspectSequence $sequence): ?ProspectEmail
    {
        return $sequence->emails
            ->filter(fn (ProspectEmail $email): bool => $email->status === ProspectEmailStatus::Sent)
            ->sortByDesc(fn (ProspectEmail $email): int => (int) $email->step)
            ->first();
    }

    private function hasAdvancedPast(ProspectEmail $email): bool
    {
        return $email->opened_at !== null || $email->clicked_at !== null;
    }

    private function isInsideEngagementWindow(ProspectSequence $sequence): bool
    {
        $latestSent = $this->latestSentEmail($sequence);

        if ($latestSent === null || $latestSent->sent_at === null) {
            return false;
        }

        if ($this->hasAdvancedPast($latestSent)) {
            return false;
        }

        $step = (int) $latestSent->step;

        if ($step === 1) {
            $days = (int) config('prospecting.sequence.step1_open_window_days', 5);

            return $latestSent->sent_at->gt(now()->subDays($days));
        }

        if ($step === 2) {
            $days = (int) config('prospecting.sequence.step2_engagement_window_days', 7);

            return $latestSent->sent_at->gt(now()->subDays($days));
        }

        return false;
    }
}
