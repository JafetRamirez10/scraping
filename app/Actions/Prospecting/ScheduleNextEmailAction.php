<?php

declare(strict_types=1);

namespace App\Actions\Prospecting;

use App\Enums\EmailQuality;
use App\Enums\ProspectEmailStatus;
use App\Models\EmailTemplate;
use App\Models\ProspectEmail;
use App\Models\SuppressionListEntry;
use App\Services\Prospecting\EmailSendWindowService;
use Carbon\Carbon;

class ScheduleNextEmailAction
{
    public function __construct(
        private readonly EmailSendWindowService $sendWindowService,
    ) {}

    public function afterSend(ProspectEmail $prospectEmail): ?ProspectEmail
    {
        $nextStep = match ((int) $prospectEmail->step) {
            1 => 2,
            2 => 3,
            default => null,
        };

        if ($nextStep === null) {
            return null;
        }

        $prospectEmail->loadMissing(['prospect', 'sequence']);

        $prospect = $prospectEmail->prospect;
        $sequence = $prospectEmail->sequence;

        if ($prospect === null || $sequence === null || ! $sequence->isActive()) {
            return null;
        }

        if (! $prospect->isContactable()) {
            return null;
        }

        if (SuppressionListEntry::query()->where('email', strtolower((string) $prospect->email))->exists()) {
            return null;
        }

        if ($prospect->email_quality === EmailQuality::Low) {
            return null;
        }

        if ($prospect->isStepDisabled($nextStep)) {
            return null;
        }

        if ($sequence->emails()->where('step', $nextStep)->exists()) {
            return null;
        }

        $template = EmailTemplate::query()
            ->where('step', $nextStep)
            ->where('is_active', true)
            ->first();

        if ($template === null) {
            return null;
        }

        $baseTime = ($prospectEmail->sent_at ?? now())->copy();
        $targetTime = $this->targetTimeForStep($nextStep, $baseTime);

        return ProspectEmail::query()->create([
            'prospect_id' => $prospect->id,
            'prospect_sequence_id' => $prospectEmail->prospect_sequence_id,
            'email_template_id' => $template->id,
            'step' => $nextStep,
            'scheduled_at' => $this->sendWindowService->nextAvailableSendTime($targetTime),
            'status' => ProspectEmailStatus::Pending,
        ]);
    }

    public function afterOpen(ProspectEmail $prospectEmail): void
    {
        if ((int) $prospectEmail->step !== 1) {
            return;
        }

        $this->afterSend($prospectEmail);
    }

    public function afterEngagement(ProspectEmail $prospectEmail): void
    {
        if ((int) $prospectEmail->step !== 2) {
            return;
        }

        $this->afterSend($prospectEmail);
    }

    private function targetTimeForStep(int $nextStep, Carbon $baseTime): Carbon
    {
        if ($nextStep === 2) {
            $businessDays = (int) config('prospecting.sequence.step2_schedule_business_days_after_step1', 4);

            return $this->sendWindowService->addBusinessDays($baseTime, $businessDays);
        }

        $days = (int) config('prospecting.sequence.step3_schedule_days_after_step2', 7);

        return $baseTime->copy()->addDays($days);
    }
}
