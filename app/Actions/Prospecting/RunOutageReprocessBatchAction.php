<?php

declare(strict_types=1);

namespace App\Actions\Prospecting;

use App\Models\ProspectEmail;
use App\Services\Prospecting\EmailSendWindowService;
use App\Services\Prospecting\EmailVerificationGate;
use App\Services\Prospecting\OutageReprocessGuard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * One outage reprocess run: paused unless enabled, stops on the circuit breakers,
 * obeys the per-app daily cap and batch size. A dry run only reads.
 */
class RunOutageReprocessBatchAction
{
    public function __construct(
        private readonly SelectOutageReprocessEmailsAction $select,
        private readonly SendOutageReprocessEmailAction $send,
        private readonly OutageReprocessGuard $guard,
        private readonly EmailSendWindowService $sendWindow,
        private readonly EmailVerificationGate $verificationGate,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(?int $limit = null, bool $dryRun = false): array
    {
        $enabled = (bool) config('prospecting.outage_reprocess.enabled', false);
        $batchSize = $limit ?? (int) config('prospecting.outage_reprocess.batch_size', 5);
        $remaining = $this->guard->remainingToday();
        $circuit = $this->guard->circuitStatus();

        $report = [
            'status' => 'ok',
            'enabled' => $enabled,
            'dry_run' => $dryRun,
            'mailer' => (string) config('prospecting.outage_reprocess.mailer', 'brevo_backlog'),
            'from' => (string) config('prospecting.outage_reprocess.from_address'),
            'daily_limit' => $this->guard->dailyLimit(),
            'sent_today' => $this->guard->sentToday(),
            'remaining_today' => $remaining,
            'batch_size' => max(0, min($batchSize, $remaining)),
            'circuit' => $circuit,
            'sent' => 0,
            'failed' => 0,
            'skipped_domain_limit' => 0,
            'held' => 0,
        ];

        if (! $dryRun && ! $enabled) {
            return ['status' => 'disabled'] + $report;
        }

        if (! $dryRun && $circuit['tripped']) {
            Log::warning('Outage reprocess stopped by circuit breaker', $circuit);

            return ['status' => 'circuit_open'] + $report;
        }

        if (! $dryRun && ! $this->sendWindow->isWithinSendWindow()) {
            return ['status' => 'outside_window'] + $report;
        }

        if ($dryRun) {
            return $this->describe($report);
        }

        if ($report['batch_size'] === 0) {
            return ['status' => 'daily_cap_reached'] + $report;
        }

        $lock = Cache::lock('prospecting:outage-reprocess', 900);

        if (! $lock->get()) {
            return ['status' => 'locked'] + $report;
        }

        try {
            $report = $this->describe($report);
            $queue = $report['queue'];

            foreach ($queue as $email) {
                if ($report['sent'] >= $report['batch_size'] || $this->guard->remainingToday() <= 0) {
                    break;
                }

                if (! $this->sendWindow->canSendToDomain((string) $email->prospect->email)) {
                    $report['skipped_domain_limit']++;

                    continue;
                }

                if (! $this->verificationGate->allowsProspectSend((string) $email->prospect->email, (int) $email->step)) {
                    $report['held']++;

                    continue;
                }

                if ($this->send->execute($email)) {
                    $report['sent']++;
                } else {
                    $report['failed']++;

                    // Stop on the first failure so a broken SMTP account is not hammered.
                    break;
                }
            }
        } finally {
            $lock->release();
        }

        $report['sent_today'] = $this->guard->sentToday();
        $report['remaining_today'] = $this->guard->remainingToday();

        return $report;
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function describe(array $report): array
    {
        $selection = $this->select->execute();
        $queue = $selection['cohort_a']->concat($selection['cohort_b_due'])->values();

        $report['cohort_a_raw'] = $selection['raw_a'];
        $report['cohort_a_eligible'] = $selection['cohort_a']->count();
        $report['cohort_a_by_step'] = $selection['cohort_a']->countBy(fn (ProspectEmail $e): string => 'step_'.$e->step)->sortKeys()->all();
        $report['cohort_a_no_engagement_sequences'] = $selection['cohort_a']->filter(fn (ProspectEmail $e): bool => $e->sequence?->cancel_reason?->value === 'no_engagement')->count();
        $report['excluded_a'] = $selection['excluded_a'];
        $report['cohort_b_raw'] = $selection['raw_b'];
        $report['cohort_b_eligible'] = $selection['cohort_b']->count();
        $report['cohort_b_due_now'] = $selection['cohort_b_due']->count();
        $report['cohort_b_by_step'] = $selection['cohort_b']->countBy(fn (ProspectEmail $e): string => 'step_'.$e->step)->sortKeys()->all();
        $report['excluded_b'] = $selection['excluded_b'];
        $report['total_eligible'] = $report['cohort_a_eligible'] + $report['cohort_b_eligible'];
        $report['days_to_drain_at_cap'] = $report['daily_limit'] > 0 ? (int) ceil($report['total_eligible'] / $report['daily_limit']) : null;
        $report['next_batch'] = $queue->take($report['batch_size'] ?: 5)->map(fn (ProspectEmail $e): array => [
            'id' => $e->id,
            'cohort' => $e->status->value === 'sent' ? 'A' : 'B',
            'prospect_id' => $e->prospect_id,
            'step' => (int) $e->step,
            'sent_at' => $e->sent_at?->toDateTimeString(),
            'scheduled_at' => $e->scheduled_at?->toDateTimeString(),
        ])->all();
        $report['queue'] = $queue;

        return $report;
    }
}
