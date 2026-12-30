<?php

declare(strict_types=1);

namespace App\Actions\Prospecting;

use App\DataTransferObjects\BacklogCandidate;
use App\Services\Prospecting\BacklogRescueGuard;
use App\Services\Prospecting\EmailSendWindowService;
use App\Services\Prospecting\EmailVerificationGate;
use Illuminate\Support\Facades\Log;

/**
 * One backlog rescue run: paused unless enabled, stops on the circuit breakers,
 * obeys its own daily cap and batch size. A dry run only reads.
 */
class RunBacklogRescueBatchAction
{
    public function __construct(
        private readonly SelectBacklogProspectsAction $select,
        private readonly SendBacklogEmailAction $send,
        private readonly BacklogRescueGuard $guard,
        private readonly EmailSendWindowService $sendWindow,
        private readonly EmailVerificationGate $verificationGate,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(?int $limit = null, ?int $maxAgeDays = null, bool $dryRun = false): array
    {
        $enabled = (bool) config('prospecting.backlog_rescue.enabled', false);
        $maxAgeDays ??= (int) config('prospecting.backlog_rescue.max_age_days', 60);
        $batchSize = $limit ?? (int) config('prospecting.backlog_rescue.batch_size', 5);
        $circuit = $this->guard->circuitStatus();
        $remaining = $this->guard->remainingToday();

        $report = [
            'status' => 'ok',
            'enabled' => $enabled,
            'dry_run' => $dryRun,
            'max_age_days' => $maxAgeDays,
            'daily_limit' => (int) config('prospecting.backlog_rescue.daily_limit', 25),
            'sent_today' => $this->guard->sentToday(),
            'remaining_today' => $remaining,
            'batch_size' => max(0, min($batchSize, $remaining)),
            'circuit' => $circuit,
            'sent' => 0,
            'failed' => 0,
            'held' => 0,
        ];

        if (! $dryRun && ! $enabled) {
            return ['status' => 'disabled'] + $report;
        }

        if (! $dryRun && $circuit['tripped']) {
            Log::warning('Backlog rescue stopped by circuit breaker', $circuit);

            return ['status' => 'circuit_open'] + $report;
        }

        if (! $dryRun && ! $this->sendWindow->isWithinSendWindow()) {
            return ['status' => 'outside_window'] + $report;
        }

        $all = $this->select->execute();
        $eligible = $all->filter(fn (BacklogCandidate $candidate): bool => $candidate->ageDays <= $maxAgeDays)->values();
        $batch = $eligible->take($report['batch_size']);

        $report['eligible'] = $eligible->count();
        $report['excluded_by_age'] = $all->count() - $eligible->count();
        $report['by_step'] = $eligible->countBy(fn (BacklogCandidate $c): string => 'step_'.$c->step)->all();
        $report['by_quality'] = $eligible->countBy(fn (BacklogCandidate $c): string => $c->quality)->all();
        $report['by_age'] = $all->countBy(fn (BacklogCandidate $c): string => match (true) {
            $c->ageDays <= 30 => '0-30d',
            $c->ageDays <= 60 => '31-60d',
            default => '>60d',
        })->all();
        $report['with_residual_pending'] = $eligible->whereNotNull('pendingEmailId')->count();
        $report['next_batch'] = $batch->map(fn (BacklogCandidate $c): array => [
            'prospect_id' => $c->prospectId,
            'step' => $c->step,
            'quality' => $c->quality,
            'age_days' => $c->ageDays,
        ])->all();

        if ($dryRun) {
            return $report;
        }

        foreach ($eligible as $candidate) {
            if ($report['sent'] >= $report['batch_size']) {
                break;
            }

            if (! $this->verificationGate->allowsProspectSend($candidate->email, $candidate->step)) {
                $report['held']++;

                continue;
            }

            if ($this->send->execute($candidate)) {
                $report['sent']++;
            } else {
                $report['failed']++;
            }
        }

        return $report;
    }
}
