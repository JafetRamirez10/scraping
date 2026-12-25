<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Prospecting\CloseSequencesWithoutNextStepAction;
use Illuminate\Console\Command;

class CloseSequencesWithoutNextStepCommand extends Command
{
    protected $signature = 'prospecting:close-no-next-step
                            {--dry-run : Report stuck sequences by step and category without closing them}
                            {--exclude-engagement-window : Skip sequences still inside the open/engagement window}
                            {--exclude-replied : Skip sequences whose prospect outcome is replied}';

    protected $description = 'Close active sequences that have no next email because the next step is missing or inactive';

    public function handle(CloseSequencesWithoutNextStepAction $closeSequences): int
    {
        $report = $closeSequences->backfill(
            (bool) $this->option('dry-run'),
            (bool) $this->option('exclude-engagement-window'),
            (bool) $this->option('exclude-replied'),
        );

        $this->line('dry_run='.($report['dry_run'] ? 'true' : 'false'));
        $this->line('exclude_engagement_window='.($report['exclude_engagement_window'] ? 'true' : 'false'));
        $this->line('exclude_replied='.($report['exclude_replied'] ? 'true' : 'false'));
        $this->line('active_without_pending='.$report['active_without_pending']);
        $this->line('eligible='.$report['eligible']);
        $this->line('excluded='.$report['excluded']);
        $this->line('closed='.$report['closed']);
        foreach ($report['by_step'] as $step => $count) {
            $this->line('step_'.$step.'='.$count);
        }

        foreach ($report['categories'] as $category => $count) {
            $this->line($category.'='.$count);
        }

        return self::SUCCESS;
    }
}
