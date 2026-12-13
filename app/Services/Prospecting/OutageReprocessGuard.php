<?php

declare(strict_types=1);

namespace App\Services\Prospecting;

use App\Enums\SuppressionReason;
use App\Models\ProspectEmail;
use App\Models\SuppressionListEntry;
use Illuminate\Database\Eloquent\Builder;

/**
 * Daily cap and circuit breakers for the outage reprocess. Every email it sends is
 * stamped with reprocessed_at, so the cap holds across scheduler ticks on one day.
 */
class OutageReprocessGuard
{
    /**
     * @return Builder<ProspectEmail>
     */
    public function sentQuery(): Builder
    {
        return ProspectEmail::query()->whereNotNull('prospect_emails.reprocessed_at');
    }

    public function dailyLimit(): int
    {
        return max(0, (int) config('prospecting.outage_reprocess.daily_limit', 0));
    }

    public function sentToday(): int
    {
        return $this->sentQuery()->where('prospect_emails.reprocessed_at', '>=', today())->count();
    }

    public function remainingToday(): int
    {
        return max(0, $this->dailyLimit() - $this->sentToday());
    }

    /**
     * @return array{sent: int, bounced: int, complaints: int, bounce_rate: float, spam_rate: float, tripped: bool, reason: string|null}
     */
    public function circuitStatus(): array
    {
        $windowDays = (int) config('prospecting.outage_reprocess.breaker_window_days', 14);
        $minSample = (int) config('prospecting.outage_reprocess.breaker_min_sample', 20);
        $bounceStop = (float) config('prospecting.outage_reprocess.bounce_rate_stop', 0.03);
        $spamStop = (float) config('prospecting.outage_reprocess.spam_rate_stop', 0.001);

        $window = fn (): Builder => $this->sentQuery()->where('prospect_emails.reprocessed_at', '>=', now()->subDays($windowDays));

        $sent = $window()->count();

        $bounced = $window()->whereHas('prospect', fn ($query) => $query->where(fn ($inner) => $inner
            ->where('bounce_count', '>', 0)
            ->orWhere('status', 'bounced')
            ->orWhereIn('email', SuppressionListEntry::query()->select('email')->where('reason', SuppressionReason::Bounce->value))))
            ->count();

        $complaints = $window()->whereHas('prospect', fn ($query) => $query
            ->whereIn('email', SuppressionListEntry::query()->select('email')->where('reason', SuppressionReason::Complaint->value)))
            ->count();

        $bounceRate = $sent > 0 ? $bounced / $sent : 0.0;
        $spamRate = $sent > 0 ? $complaints / $sent : 0.0;

        $reason = match (true) {
            $sent >= $minSample && $bounceRate > $bounceStop => 'bounce_rate',
            $complaints > 0 && $spamRate > $spamStop => 'spam_rate',
            default => null,
        };

        return [
            'sent' => $sent,
            'bounced' => $bounced,
            'complaints' => $complaints,
            'bounce_rate' => round($bounceRate, 4),
            'spam_rate' => round($spamRate, 4),
            'tripped' => $reason !== null,
            'reason' => $reason,
        ];
    }
}
