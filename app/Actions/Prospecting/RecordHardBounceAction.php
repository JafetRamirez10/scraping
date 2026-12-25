<?php

declare(strict_types=1);

namespace App\Actions\Prospecting;

use App\Enums\ProspectEmailStatus;
use App\Enums\ProspectStatus;
use App\Enums\SequenceCancelReason;
use App\Enums\SuppressionReason;
use App\Models\Prospect;
use App\Models\ProspectEmail;
use App\Services\Prospecting\EmailSendWindowService;

class RecordHardBounceAction
{
    public function __construct(
        private readonly CancelProspectSequenceAction $cancelSequence,
        private readonly EmailSendWindowService $sendWindowService,
    ) {}

    public function execute(Prospect $prospect, ProspectStatus $status = ProspectStatus::Bounced): void
    {
        $prospect->increment('bounce_count');

        $this->cancelSequence->addToSuppressionList($prospect->email, SuppressionReason::Bounce);
        $this->cancelSequence->execute(
            $prospect,
            SequenceCancelReason::Bounce,
            $status,
        );

        $sequence = $prospect->sequence()->first();

        if ($sequence !== null && $sequence->cancel_reason !== SequenceCancelReason::Bounce) {
            $sequence->update([
                'cancelled_at' => $sequence->cancelled_at ?? now(),
                'completed_at' => $sequence->completed_at ?? now(),
                'cancel_reason' => SequenceCancelReason::Bounce,
            ]);

            ProspectEmail::query()
                ->where('prospect_sequence_id', $sequence->id)
                ->where('status', ProspectEmailStatus::Pending)
                ->update([
                    'status' => ProspectEmailStatus::Skipped,
                    'error_message' => 'Sequence cancelled: '.SequenceCancelReason::Bounce->value,
                ]);
        }

        $this->sendWindowService->incrementDailyStat('bounced_count');
    }
}
