<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Prospecting\CloseSequencesWithoutNextStepAction;
use Illuminate\Console\Command;

class CloseSequencesWithoutNextStepCommand extends Command
{
    protected $signature = 'prospecting:close-no-next-step
                            {--dry-run : Report stuck sequences by group without closing them}';

    protected $description = 'Close stuck active sequences using the approved no-next-step, reply, bounce and skip groups';

    public function handle(CloseSequencesWithoutNextStepAction $closeSequences): int
    {
        $report = $closeSequences->backfill((bool) $this->option('dry-run'));

        $this->line('dry_run='.($report['dry_run'] ? 'true' : 'false'));
        $this->line('active_without_pending='.$report['active_without_pending']);
        $this->line('eligible='.$report['eligible']);
        $this->line('skipped='.$report['skipped']);
        $this->line('closed='.$report['closed']);

        foreach ($report['by_step'] as $step => $count) {
            $this->line('step_'.$step.'='.$count);
        }

        foreach ($report['groups'] as $group => $count) {
            $this->line($group.'='.$count);
        }

        foreach ($report['categories'] as $category => $count) {
            $this->line($category.'='.$count);
        }

        return self::SUCCESS;
    }
}
