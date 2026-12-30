<?php

declare(strict_types=1);

namespace App\Services\Prospecting;

use App\Actions\Prospecting\HandleBrevoWebhookAction;
use App\Enums\ProspectEmailStatus;
use App\Models\ProcessedWebhookEvent;
use App\Models\ProspectEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * Daily cap, hourly pacing and hard-bounce circuit breaker for normal outreach.
 * The breaker reuses the outage-reprocess rules: 14-day window, minimum 100 sends,
 * and only definitive hard_bounce events matched by provider_message_id.
 */
class OutreachSendGuard
{
    public function __construct(
        private readonly EmailSendWindowService $sendWindow,
    ) {}

    public function dailyLimit(): int
    {
        return max(0, (int) config('prospecting.email.daily_limit', 300));
    }

    /**
     * Counts every prospect email this instance marked sent today, including
     * follow-ups created by outage-reprocess and later sent by the normal flow.
     */
    public function sentToday(): int
    {
        return $this->sendWindow->sentCountToday();
    }

    public function remainingToday(): int
    {
        return max(0, $this->dailyLimit() - $this->sentToday());
    }

    public function sentThisHour(): int
    {
        return $this->sentQuery()
            ->where('prospect_emails.sent_at', '>=', now()->copy()->startOfHour())
            ->count();
    }

    /**
     * Brevo runs hourly, so each tick may send only its catch-up slice. The last
     * hour of the 9–18 window can drain whatever is left, which lets a cap of 280
     * be reached. MailRush already paces itself with a per-window limit.
     */
    public function allowanceThisRun(): int
    {
        $remainingToday = $this->remainingToday();

        if ($remainingToday <= 0) {
            return 0;
        }

        if (strtolower((string) config('mail.provider', 'brevo')) === 'mailrush') {
            return $remainingToday;
        }

        $hoursLeft = $this->sendWindow->remainingSendHoursIncludingCurrent();
        $sentThisHour = $this->sentThisHour();
        $budgetThisHour = (int) ceil(($remainingToday + $sentThisHour) / $hoursLeft);

        return max(0, min($remainingToday, $budgetThisHour - $sentThisHour));
    }

    /**
     * @return array{sent: int, bounced: int, bounce_rate: float, tripped: bool, reason: string|null}
     */
    public function circuitStatus(): array
    {
        $windowDays = (int) config('prospecting.email.breaker_window_days', 14);
        $minSample = (int) config('prospecting.email.breaker_min_sample', 100);
        $bounceStop = (float) config('prospecting.email.hard_bounce_rate_stop', 0.06);

        $window = fn (): Builder => $this->sentQuery()
            ->where('prospect_emails.sent_at', '>=', now()->subDays($windowDays));

        $sent = $window()->count();

        $hardBouncedIds = [];

        foreach (ProcessedWebhookEvent::query()->where('event_key', 'like', 'hard_bounce:%')->pluck('event_key') as $eventKey) {
            $hardBouncedIds[HandleBrevoWebhookAction::normalizeMessageId(substr((string) $eventKey, strlen('hard_bounce:')))] = true;
        }

        $bounced = $hardBouncedIds === [] ? 0 : $window()
            ->whereNotNull('prospect_emails.provider_message_id')
            ->pluck('prospect_emails.provider_message_id')
            ->filter(fn ($messageId): bool => isset($hardBouncedIds[HandleBrevoWebhookAction::normalizeMessageId($messageId)]))
            ->count();

        $bounceRate = $sent > 0 ? $bounced / $sent : 0.0;
        $tripped = $sent >= $minSample && $bounceRate > $bounceStop;

        return [
            'sent' => $sent,
            'bounced' => $bounced,
            'bounce_rate' => round($bounceRate, 4),
            'tripped' => $tripped,
            'reason' => $tripped ? 'bounce_rate' : null,
        ];
    }

    public function tripIfOpen(): bool
    {
        $circuit = $this->circuitStatus();

        if (! $circuit['tripped']) {
            return false;
        }

        Log::warning('Normal outreach stopped by hard-bounce circuit breaker', $circuit);

        return true;
    }

    /**
     * @return Builder<ProspectEmail>
     */
    private function sentQuery(): Builder
    {
        return ProspectEmail::query()
            ->where('prospect_emails.status', ProspectEmailStatus::Sent->value)
            ->whereNotNull('prospect_emails.sent_at');
    }
}
