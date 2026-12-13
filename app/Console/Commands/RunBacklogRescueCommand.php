<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Prospecting\RunBacklogRescueBatchAction;
use Illuminate\Console\Command;

class RunBacklogRescueCommand extends Command
{
    protected $signature = 'prospecting:backlog-rescue
                            {--dry-run : Show eligible counts and the next batch without sending or writing}
                            {--limit= : Max emails for this run (still capped by the daily limit)}
                            {--max-age= : Max days since the last sent email}';

    protected $description = 'Send step 2/3 to no_engagement sequences through the brevo_backlog mailer';

    public function handle(RunBacklogRescueBatchAction $run): int
    {
        $limit = $this->option('limit') !== null ? max(0, (int) $this->option('limit')) : null;
        $maxAge = $this->option('max-age') !== null ? max(0, (int) $this->option('max-age')) : null;

        $report = $run->execute($limit, $maxAge, (bool) $this->option('dry-run'));
        $circuit = $report['circuit'];

        $this->line(sprintf(
            'status=%s enabled=%s dry_run=%s max_age_days=%d daily_limit=%d sent_today=%d remaining_today=%d batch_size=%d',
            $report['status'],
            $report['enabled'] ? 'true' : 'false',
            $report['dry_run'] ? 'true' : 'false',
            $report['max_age_days'],
            $report['daily_limit'],
            $report['sent_today'],
            $report['remaining_today'],
            $report['batch_size'],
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

        if (array_key_exists('eligible', $report)) {
            $this->line(sprintf(
                'eligible=%d excluded_by_age=%d with_residual_pending=%d',
                $report['eligible'],
                $report['excluded_by_age'],
                $report['with_residual_pending'],
            ));
            $this->line('by_step='.json_encode($report['by_step']).' by_quality='.json_encode($report['by_quality']).' by_age(all)='.json_encode($report['by_age']));

            foreach ($report['next_batch'] as $row) {
                $this->line(sprintf('  next prospect_id=%d step=%d quality=%s age_days=%d', $row['prospect_id'], $row['step'], $row['quality'], $row['age_days']));
            }
        }

        $this->line(sprintf('sent=%d failed=%d', $report['sent'], $report['failed']));

        return self::SUCCESS;
    }
}
