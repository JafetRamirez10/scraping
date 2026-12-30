<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Prospecting\CheckVerifierHeartbeatAction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class CheckVerifierHeartbeatJob implements ShouldQueue
{
    use Queueable;

    public function handle(CheckVerifierHeartbeatAction $check): void
    {
        $check->execute();
    }
}
