<?php

declare(strict_types=1);

namespace App\Actions\Prospecting;

use App\Services\Prospecting\EmailSendWindowService;

/**
 * Follow-up sequences no longer depend on opens or clicks: step 2 is scheduled
 * automatically after step 1 is sent, and step 3 after step 2 is sent.
 * This action is intentionally a no-op so sequences are never closed for lack
 * of opens/clicks (even if an older queued job runs).
 */
class CheckEngagementTimeoutsAction
{
    public function __construct(
        private readonly CancelProspectSequenceAction $cancelSequence,
        private readonly EmailSendWindowService $sendWindowService,
    ) {}

    public function execute(): void
    {
        // Intentionally left empty: do not close sequences for lack of opens or clicks.
    }
}
