<?php

declare(strict_types=1);

namespace App\Actions\Prospecting;

use App\Enums\ProspectEmailStatus;
use App\Enums\ProspectOutcome;
use App\Enums\ProspectStatus;
use App\Enums\SequenceCancelReason;
use App\Enums\SuppressionReason;
use App\Models\EmailTemplate;
use App\Models\Prospect;
use App\Models\ProspectEmail;
use App\Models\ProspectSequence;
use App\Models\SuppressionListEntry;
use Illuminate\Support\Collection;

class CloseSequencesWithoutNextStepAction
{
    public const GROUP_CLOSE_NO_NEXT_STEP = 'close_no_next_step';

    public const GROUP_CLOSE_REPLY = 'close_reply';

    public const GROUP_SKIP_ENGAGEMENT_WINDOW = 'skip_engagement_window';

    public const GROUP_CLOSE_BOUNCE_INVALID = 'close_bounce_invalid';

    public const GROUP_SKIP_DOMAIN_DAILY_LIMIT = 'skip_domain_daily_limit';

    public const GROUP_OTHER = 'other';

    public const DOMAIN_DAILY_LIMIT_MESSAGE = 'Domain daily limit reached';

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
     *     active_without_pending: int,
     *     eligible: int,
     *     closed: int,
     *     skipped: int,
     *     by_step: array<int, int>,
     *     categories: array<string, int>,
     *     groups: array<string, int>
     * }
     */
    public function backfill(bool $dryRun): array
    {
        $byStep = [1 => 0, 2 => 0, 3 => 0];
        $categories = [
            'last_step_sent' => 0,
            'next_step_unavailable' => 0,
            'inside_engagement_window' => 0,
            'outcome_replied' => 0,
            'step_skipped' => 0,
            'prospect_invalid' => 0,
            'step1_rejected_550' => 0,
            'domain_daily_limit' => 0,
            'other' => 0,
        ];
        $groups = [
            self::GROUP_CLOSE_NO_NEXT_STEP => 0,
            self::GROUP_CLOSE_REPLY => 0,
            self::GROUP_SKIP_ENGAGEMENT_WINDOW => 0,
            self::GROUP_CLOSE_BOUNCE_INVALID => 0,
            self::GROUP_SKIP_DOMAIN_DAILY_LIMIT => 0,
            self::GROUP_OTHER => 0,
        ];
        $activeWithoutPending = 0;
        $eligible = 0;
        $closed = 0;
        $skipped = 0;

        ProspectSequence::query()
            ->whereNull('completed_at')
            ->whereNull('cancelled_at')
            ->with(['prospect', 'emails'])
            ->orderBy('id')
            ->chunkById(200, function (Collection $sequences) use (
                $dryRun,
                &$byStep,
                &$categories,
                &$groups,
                &$activeWithoutPending,
                &$eligible,
                &$closed,
                &$skipped,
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

                    $group = $classification['group'];
                    $groups[$group] = ($groups[$group] ?? 0) + 1;

                    if (! $classification['actionable']) {
                        $skipped++;

                        continue;
                    }

                    $eligible++;

                    if ($dryRun || $sequence->prospect === null) {
                        continue;
                    }

                    $this->apply($sequence->prospect, $group);
                    $closed++;
                }
            });

        ksort($byStep);

        return [
            'dry_run' => $dryRun,
            'active_without_pending' => $activeWithoutPending,
            'eligible' => $eligible,
            'closed' => $closed,
            'skipped' => $skipped,
            'by_step' => $byStep,
            'categories' => $categories,
            'groups' => $groups,
        ];
    }

    public function isClosable(ProspectSequence $sequence): bool
    {
        return $this->classify($sequence)['actionable'];
    }

    /**
     * @return array{
     *     group: string,
     *     actionable: bool,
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
        $stepOneUnsent = ! $this->hasSentStep($sequence, 1);
        $domainLimit = $stepOneUnsent && $this->hasStepOneError($sequence, self::DOMAIN_DAILY_LIMIT_MESSAGE);
        $rejected550 = $stepOneUnsent && $this->hasStepOne550($sequence);
        $prospectInvalid = $sequence->prospect?->status === ProspectStatus::Invalid;
        $advanced = $this->latestSentEmail($sequence) !== null;
        $hasSkipped = $sequence->emails->contains(
            fn (ProspectEmail $email): bool => $email->status === ProspectEmailStatus::Skipped,
        );
        $categories = [];

        if ($insideWindow) {
            $categories[] = 'inside_engagement_window';
        }

        if ($outcomeReplied) {
            $categories[] = 'outcome_replied';
        }

        if ($prospectInvalid) {
            $categories[] = 'prospect_invalid';
        }

        if ($rejected550) {
            $categories[] = 'step1_rejected_550';
        }

        if ($domainLimit) {
            $categories[] = 'domain_daily_limit';
        }

        if ($hasSkipped) {
            $categories[] = 'step_skipped';
        }

        $lastStepSent = false;
        $nextStepUnavailable = false;

        if ($sequence->isActive() && $this->hasNoPendingEmail($sequence) && $advanced) {
            $latestSent = $this->latestSentEmail($sequence);
            $step = (int) $latestSent->step;
            $lastConfiguredStep = (int) EmailTemplate::query()->max('step');
            $nextStep = $step + 1;
            $nextEmailExists = $sequence->emails->contains(
                fn (ProspectEmail $email): bool => (int) $email->step === $nextStep,
            );

            if ($lastConfiguredStep > 0 && $step >= $lastConfiguredStep) {
                $lastStepSent = true;
                $categories[] = 'last_step_sent';
            } elseif (! $nextEmailExists
                && $this->hasAdvancedPast($latestSent)
                && $this->nextStepIsUnavailable($nextStep)
            ) {
                $nextStepUnavailable = true;
                $categories[] = 'next_step_unavailable';
            }
        }

        $group = self::GROUP_OTHER;

        if ($insideWindow) {
            $group = self::GROUP_SKIP_ENGAGEMENT_WINDOW;
        } elseif ($domainLimit) {
            $group = self::GROUP_SKIP_DOMAIN_DAILY_LIMIT;
        } elseif ($stepOneUnsent && ($rejected550 || $prospectInvalid)) {
            $group = self::GROUP_CLOSE_BOUNCE_INVALID;
        } elseif ($outcomeReplied) {
            $group = self::GROUP_CLOSE_REPLY;
        } elseif ($lastStepSent || $nextStepUnavailable || ($hasSkipped && $advanced)) {
            $group = self::GROUP_CLOSE_NO_NEXT_STEP;
        }

        if ($categories === []) {
            $categories[] = 'other';
        }

        return [
            'group' => $group,
            'actionable' => in_array($group, [
                self::GROUP_CLOSE_NO_NEXT_STEP,
                self::GROUP_CLOSE_REPLY,
                self::GROUP_CLOSE_BOUNCE_INVALID,
            ], true),
            'inside_engagement_window' => $insideWindow,
            'outcome_replied' => $outcomeReplied,
            'categories' => array_values(array_unique($categories)),
        ];
    }

    private function apply(Prospect $prospect, string $group): void
    {
        if ($group === self::GROUP_CLOSE_REPLY) {
            $this->cancelSequence->execute($prospect, SequenceCancelReason::Reply);

            return;
        }

        if ($group === self::GROUP_CLOSE_BOUNCE_INVALID) {
            $this->cancelSequence->execute(
                $prospect,
                SequenceCancelReason::Bounce,
                ProspectStatus::Invalid,
            );

            $email = strtolower((string) $prospect->email);

            if (! SuppressionListEntry::query()->where('email', $email)->exists()) {
                $this->cancelSequence->addToSuppressionList($email, SuppressionReason::Bounce);
            }

            return;
        }

        $this->close($prospect);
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

    private function hasSentStep(ProspectSequence $sequence, int $step): bool
    {
        return $sequence->emails->contains(
            fn (ProspectEmail $email): bool => (int) $email->step === $step
                && $email->status === ProspectEmailStatus::Sent,
        );
    }

    private function hasStepOneError(ProspectSequence $sequence, string $message): bool
    {
        return $sequence->emails->contains(
            fn (ProspectEmail $email): bool => (int) $email->step === 1
                && (string) $email->error_message === $message,
        );
    }

    private function hasStepOne550(ProspectSequence $sequence): bool
    {
        return $sequence->emails->contains(function (ProspectEmail $email): bool {
            if ((int) $email->step !== 1) {
                return false;
            }

            return str_contains((string) $email->error_message, '550');
        });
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
