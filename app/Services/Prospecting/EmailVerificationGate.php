<?php

declare(strict_types=1);

namespace App\Services\Prospecting;

use App\Enums\ProspectEmailStatus;
use App\Models\EmailVerification;
use App\Models\ProspectEmail;
use App\Models\VerifierHeartbeat;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fail-closed send gate. A prospect email leaves only when the external verifier
 * approved that exact address, the result is unexpired, and smtpverify beat
 * within the last 45 minutes. Any missing row, missing table, DB error, expiry
 * or stale heartbeat holds the send.
 */
class EmailVerificationGate
{
    public const HEARTBEAT_NAME = 'smtpverify';

    public const HEARTBEAT_MAX_AGE_MINUTES = 45;

    /** @var list<string> */
    public const APPROVED_DECISIONS = [
        'approved',
        'approved_catch_all',
        'approved_unknown',
    ];

    public function enabled(): bool
    {
        return (bool) config('prospecting.verification.enabled', true);
    }

    public function normalize(string $email): string
    {
        return strtolower(trim($email));
    }

    public function allowsProspectSend(string $email, int $step): bool
    {
        if (! $this->enabled()) {
            return true;
        }

        $decision = $this->approvedDecision($email);

        if ($decision === null) {
            return false;
        }

        if ($step === 1 && $decision === 'approved_catch_all' && $this->catchAllFirstStepCapReached()) {
            Log::info('Prospect email held by catch-all daily cap', [
                'email' => $this->normalize($email),
                'step' => $step,
            ]);

            return false;
        }

        return true;
    }

    public function allowsTestSend(string $email): bool
    {
        if (! $this->enabled()) {
            return true;
        }

        if ($this->isInternalAllowlisted($email)) {
            return true;
        }

        return $this->approvedDecision($email) !== null;
    }

    public function heartbeatIsFresh(): bool
    {
        if (! $this->enabled()) {
            return true;
        }

        try {
            $beatAt = VerifierHeartbeat::query()
                ->where('name', self::HEARTBEAT_NAME)
                ->value('beat_at');
        } catch (Throwable $exception) {
            Log::warning('Verifier heartbeat could not be read', [
                'error' => $exception->getMessage(),
            ]);

            return false;
        }

        if ($beatAt === null || $beatAt === '') {
            return false;
        }

        try {
            $beat = Carbon::parse((string) $beatAt, 'UTC');
        } catch (Throwable) {
            return false;
        }

        return $beat->gt(Carbon::now('UTC')->subMinutes(self::HEARTBEAT_MAX_AGE_MINUTES));
    }

    public function catchAllFirstStepSentToday(): int
    {
        try {
            $emails = ProspectEmail::query()
                ->with('prospect')
                ->where('step', 1)
                ->where('status', ProspectEmailStatus::Sent)
                ->where('sent_at', '>=', today())
                ->get()
                ->map(fn (ProspectEmail $email): string => $this->normalize((string) $email->prospect?->email))
                ->filter()
                ->values();

            if ($emails->isEmpty()) {
                return 0;
            }

            $catchAll = EmailVerification::query()
                ->where('decision', 'approved_catch_all')
                ->whereIn('email', $emails->unique()->all())
                ->pluck('email')
                ->map(fn ($email): string => $this->normalize((string) $email))
                ->flip();

            return $emails->filter(fn (string $email): bool => $catchAll->has($email))->count();
        } catch (Throwable $exception) {
            Log::warning('Catch-all daily count could not be read', [
                'error' => $exception->getMessage(),
            ]);

            return PHP_INT_MAX;
        }
    }

    public function catchAllFirstStepCapReached(): bool
    {
        $cap = max(0, (int) config('prospecting.verification.catch_all_daily_limit', 10));

        return $this->catchAllFirstStepSentToday() >= $cap;
    }

    public function isInternalAllowlisted(string $email): bool
    {
        $normalized = $this->normalize($email);

        return in_array($normalized, $this->internalAllowlist(), true);
    }

    /**
     * @return list<string>
     */
    public function internalAllowlist(): array
    {
        return array_values(array_filter(array_map(
            fn (mixed $email): string => $this->normalize((string) $email),
            (array) config('prospecting.verification.internal_allowlist', []),
        )));
    }

    private function approvedDecision(string $email): ?string
    {
        if (! $this->heartbeatIsFresh()) {
            return null;
        }

        $normalized = $this->normalize($email);

        if ($normalized === '') {
            return null;
        }

        try {
            $row = EmailVerification::query()->where('email', $normalized)->first();
        } catch (Throwable $exception) {
            Log::warning('Email verification could not be read', [
                'email' => $normalized,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        if ($row === null) {
            return null;
        }

        $decision = (string) $row->decision;

        if (! in_array($decision, self::APPROVED_DECISIONS, true)) {
            return null;
        }

        try {
            $expiresAt = Carbon::parse((string) $row->expires_at, 'UTC');
        } catch (Throwable) {
            return null;
        }

        if ($expiresAt->lte(Carbon::now('UTC'))) {
            return null;
        }

        return $decision;
    }
}
