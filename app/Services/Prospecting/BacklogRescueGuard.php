<?php

declare(strict_types=1);

namespace App\Services\Prospecting;

use App\Enums\ProspectEmailStatus;
use App\Enums\SequenceCancelReason;
use App\Enums\SuppressionReason;
use App\Models\ProspectEmail;
use App\Models\SuppressionListEntry;
use Illuminate\Database\Eloquent\Builder;

/**
 * Daily cap and circuit breakers for the backlog rescue. Backlog sends are the
 * emails sent after their sequence was closed as no_engagement (the normal flow
 * never sends those), so they are counted apart from daily_email_stats.
 */
class BacklogRescueGuard
{
    /**
     * @return Builder<ProspectEmail>
     */
    public function sentQuery(): Builder
    {
        return ProspectEmail::query()
            ->where('prospect_emails.status', ProspectEmailStatus::Sent->value)
            ->whereNotNull('prospect_emails.sent_at')
            ->whereHas('sequence', fn ($query) => $query
                ->where('cancel_reason', SequenceCancelReason::NoEngagement->value)
                ->whereColumn('prospect_sequences.cancelled_at', '<', 'prospect_emails.sent_at'));
    }

    public function sentToday(): int
    {
        return $this->sentQuery()->where('prospect_emails.sent_at', '>=', today())->count();
    }

    public function remainingToday(): int
    {
        return max(0, (int) config('prospecting.backlog_rescue.daily_limit', 25) - $this->sentToday());
    }

    /**
     * @return array{sent: int, bounced: int, complaints: int, bounce_rate: float, spam_rate: float, tripped: bool, reason: string|null}
     */
    public function circuitStatus(): array
    {
        $windowDays = (int) config('prospecting.backlog_rescue.breaker_window_days', 14);
        $minSample = (int) config('prospecting.backlog_rescue.breaker_min_sample', 20);
        $bounceStop = (float) config('prospecting.backlog_rescue.bounce_rate_stop', 0.03);
        $spamStop = (float) config('prospecting.backlog_rescue.spam_rate_stop', 0.001);

        $window = fn (): Builder => $this->sentQuery()->where('prospect_emails.sent_at', '>=', now()->subDays($windowDays));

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
