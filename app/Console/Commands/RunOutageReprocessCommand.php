<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Prospecting\RunOutageReprocessBatchAction;
use Illuminate\Console\Command;

class RunOutageReprocessCommand extends Command
{
    protected $signature = 'prospecting:outage-reprocess
                            {--dry-run : Show cohort counts and the next batch without sending or writing}
                            {--limit= : Max emails for this run (still capped by the daily limit)}
                            {--since= : Cohort A sent_at lower bound (default config)}
                            {--until= : Cohort A sent_at upper bound (default config)}
                            {--pending-since= : Cohort B scheduled_at lower bound (default config)}';

    protected $description = 'Re-send the c1e24d001 outage emails (undelivered sent + pending) through the brevo_backlog mailer';

    public function handle(RunOutageReprocessBatchAction $run): int
    {
        foreach (['since' => 'sent_since', 'until' => 'sent_until', 'pending-since' => 'pending_since'] as $option => $key) {
            if ($this->option($option) !== null) {
                config(['prospecting.outage_reprocess.'.$key => (string) $this->option($option)]);
            }
        }

        $limit = $this->option('limit') !== null ? max(0, (int) $this->option('limit')) : null;
        $report = $run->execute($limit, (bool) $this->option('dry-run'));
        $circuit = $report['circuit'];

        $this->line(sprintf(
            'status=%s enabled=%s dry_run=%s mailer=%s from=%s daily_limit=%d sent_today=%d remaining_today=%d batch_size=%d',
            $report['status'],
            $report['enabled'] ? 'true' : 'false',
            $report['dry_run'] ? 'true' : 'false',
            $report['mailer'],
            $report['from'],
            $report['daily_limit'],
            $report['sent_today'],
            $report['remaining_today'],
            $report['batch_size'],
        ));
        $this->line(sprintf(
            'window sent_since=%s sent_until=%s pending_since=%s',
            config('prospecting.outage_reprocess.sent_since'),
            config('prospecting.outage_reprocess.sent_until'),
            config('prospecting.outage_reprocess.pending_since'),
        ));
        $this->line(sprintf(
            'circuit tripped=%s reason=%s window_sent=%d bounced=%d complaints=%d bounce_rate=%s spam_rate=%s',
            $circuit['tripped'] ? 'true' : 'false',
            $circuit['reason'] ?? '-',
            $circuit['sent'],
            $circuit['bounced'],
            $circuit['complaints'],
            $circuit['bounce_rate'],
            $circuit['spam_rate'],
        ));

        if (array_key_exists('total_eligible', $report)) {
            $this->line(sprintf(
                'cohort_a raw=%d eligible=%d no_engagement_sequences_to_reopen=%d by_step=%s excluded=%s',
                $report['cohort_a_raw'],
                $report['cohort_a_eligible'],
                $report['cohort_a_no_engagement_sequences'],
                json_encode((object) $report['cohort_a_by_step']),
                json_encode((object) $report['excluded_a']),
            ));
            $this->line(sprintf(
                'cohort_b raw=%d eligible=%d due_now=%d by_step=%s excluded=%s',
                $report['cohort_b_raw'],
                $report['cohort_b_eligible'],
                $report['cohort_b_due_now'],
                json_encode((object) $report['cohort_b_by_step']),
                json_encode((object) $report['excluded_b']),
            ));
            $this->line(sprintf(
                'total_eligible=%d days_to_drain_at_cap=%s',
                $report['total_eligible'],
                $report['days_to_drain_at_cap'] ?? '-',
            ));

            foreach ($report['next_batch'] as $row) {
                $this->line(sprintf(
                    '  next id=%d cohort=%s prospect_id=%d step=%d sent_at=%s scheduled_at=%s',
                    $row['id'], $row['cohort'], $row['prospect_id'], $row['step'], $row['sent_at'] ?? '-', $row['scheduled_at'] ?? '-',
                ));
            }
        }

        $this->line(sprintf('sent=%d failed=%d skipped_domain_limit=%d', $report['sent'], $report['failed'], $report['skipped_domain_limit']));

        return self::SUCCESS;
    }
}
