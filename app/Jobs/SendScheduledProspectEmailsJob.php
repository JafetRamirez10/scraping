<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Prospecting\SendProspectEmailAction;
use App\Enums\ProspectEmailStatus;
use App\Exceptions\MailRushRateLimited;
use App\Models\ProspectEmail;
use App\Services\Prospecting\EmailSendWindowService;
use App\Services\Prospecting\OutreachSendGuard;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class SendScheduledProspectEmailsJob implements ShouldQueue
{
    use Queueable;

    public function handle(
        SendProspectEmailAction $sendAction,
        EmailSendWindowService $sendWindow,
        OutreachSendGuard $guard,
    ): void {
        // OUTREACH_SENDING_ENABLED=false pausa los envios normales sin tocar las filas pending.
        if (! (bool) config('prospecting.email.sending_enabled', true)) {
            return;
        }

        if (! $sendWindow->isWithinSendWindow()) {
            return;
        }

        if ($this->mailRushCoolingDown()) {
            return;
        }

        if ($guard->tripIfOpen()) {
            return;
        }

        if (! $sendWindow->canSendMoreToday()) {
            return;
        }

        $allowance = $guard->allowanceThisRun();

        $windowLimit = $this->mailRushWindowLimit();

        if ($windowLimit !== null) {
            $windowSeconds = max(1, (int) config('prospecting.email.mailrush_window_seconds', 300));

            $sentInWindow = ProspectEmail::query()
                ->where('status', ProspectEmailStatus::Sent)
                ->where('sent_at', '>', now()->subSeconds($windowSeconds))
                ->count();

            $allowance = min($allowance, max(0, $windowLimit - $sentInWindow));
        }

        if ($allowance <= 0) {
            return;
        }

        $lock = Cache::lock('prospecting:normal-send', 840);

        if (! $lock->get()) {
            return;
        }

        try {
            $sentThisRun = 0;

            ProspectEmail::query()
                ->with(['prospect.category', 'template', 'sequence'])
                ->where('status', ProspectEmailStatus::Pending)
                ->where('scheduled_at', '<=', now())
                ->where(function ($query): void {
                    $query->where(function ($query): void {
                        $query->where('step', '!=', 1)
                            ->orWhereHas('prospect', fn ($prospect) => $prospect->where('disable_step_1', false));
                    })->where(function ($query): void {
                        $query->where('step', '!=', 2)
                            ->orWhereHas('prospect', fn ($prospect) => $prospect->where('disable_step_2', false));
                    })->where(function ($query): void {
                        $query->where('step', '!=', 3)
                            ->orWhereHas('prospect', fn ($prospect) => $prospect
                                ->where('disable_step_2', false)
                                ->where('disable_step_3', false));
                    });
                })
                ->orderBy('scheduled_at')
                ->orderBy('id')
                ->limit($allowance)
                ->each(function (ProspectEmail $prospectEmail) use ($sendAction, $sendWindow, $guard, $allowance, &$sentThisRun) {
                    if (! $sendWindow->canSendMoreToday() || $guard->remainingToday() <= 0 || $sentThisRun >= $allowance) {
                        return false;
                    }

                    try {
                        if ($sendAction->execute($prospectEmail)) {
                            $sentThisRun++;
                        }
                    } catch (MailRushRateLimited $exception) {
                        Cache::put(
                            'mailrush:retry_at',
                            now()->addSeconds($exception->retryAfterSeconds),
                            $exception->retryAfterSeconds,
                        );

                        return false;
                    }
                });
        } finally {
            $lock->release();
        }
    }

    private function mailRushWindowLimit(): ?int
    {
        if (strtolower((string) config('mail.provider', 'brevo')) !== 'mailrush') {
            return null;
        }

        $limit = (int) config('prospecting.email.mailrush_max_per_window', 100);

        return $limit > 0 ? $limit : null;
    }

    private function mailRushCoolingDown(): bool
    {
        if (strtolower((string) config('mail.provider', 'brevo')) !== 'mailrush') {
            return false;
        }

        $retryAt = Cache::get('mailrush:retry_at');

        return $retryAt instanceof CarbonInterface && now()->lt($retryAt);
    }
}
