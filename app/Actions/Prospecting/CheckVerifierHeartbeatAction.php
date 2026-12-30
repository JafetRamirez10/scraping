<?php

declare(strict_types=1);

namespace App\Actions\Prospecting;

use App\Mail\VerifierHeartbeatAlertMail;
use App\Services\Prospecting\EmailVerificationGate;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class CheckVerifierHeartbeatAction
{
    public const INCIDENT_CACHE_KEY = 'verifier:smtpverify:stale';

    public function __construct(
        private readonly EmailVerificationGate $gate,
    ) {}

    public function execute(): void
    {
        if (! $this->gate->enabled()) {
            return;
        }

        $fresh = $this->gate->heartbeatIsFresh();
        $incidentOpen = (bool) Cache::get(self::INCIDENT_CACHE_KEY, false);

        if (! $fresh && ! $incidentOpen) {
            $this->notify(recovered: false);
            Cache::forever(self::INCIDENT_CACHE_KEY, true);

            return;
        }

        if ($fresh && $incidentOpen) {
            $this->notify(recovered: true);
            Cache::forget(self::INCIDENT_CACHE_KEY);
        }
    }

    private function notify(bool $recovered): void
    {
        $to = trim((string) config('prospecting.verification.alert_email', ''));
        $fromAddress = (string) config('mail.alert.from.address');
        $host = (string) config('mail.mailers.smtp_alert.host');

        if ($to === '' || $fromAddress === '' || $host === '') {
            return;
        }

        try {
            Mail::mailer('smtp_alert')->to($to)->send(new VerifierHeartbeatAlertMail($recovered));
        } catch (Throwable $exception) {
            Log::error('Verifier heartbeat alert failed', [
                'recovered' => $recovered,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
