<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Prospecting\RunOutageReprocessBatchAction;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendOutageReprocessBatchJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $uniqueFor = 840;

    public function handle(RunOutageReprocessBatchAction $run): void
    {
        $run->execute();
    }
}
