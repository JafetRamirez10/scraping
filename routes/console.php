<?php

use App\Jobs\ActivateDiscoveredProspectsJob;
use App\Jobs\CheckEngagementTimeoutsJob;
use App\Jobs\CheckVerifierHeartbeatJob;
use App\Jobs\ProcessDueCategoryScrapesJob;
use App\Jobs\SendBacklogRescueBatchJob;
use App\Jobs\SendOutageReprocessBatchJob;
use App\Jobs\SendScheduledProspectEmailsJob;
use App\Jobs\UpdateSerpApiCreditsCacheJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new ProcessDueCategoryScrapesJob)->everyThirtyMinutes();
Schedule::job(new ActivateDiscoveredProspectsJob)->everyFifteenMinutes();
Schedule::job(new SendScheduledProspectEmailsJob)
    ->hourly()
    ->when(fn (): bool => (bool) config('prospecting.email.sending_enabled', true))
    ->when(fn (): bool => strtolower((string) config('mail.provider', 'brevo')) !== 'mailrush');

Schedule::job(new SendScheduledProspectEmailsJob)
    ->everyMinute()
    ->when(fn (): bool => (bool) config('prospecting.email.sending_enabled', true))
    ->when(fn (): bool => strtolower((string) config('mail.provider', 'brevo')) === 'mailrush');
Schedule::job(new CheckEngagementTimeoutsJob)->everySixHours();
Schedule::job(new CheckVerifierHeartbeatJob)->everyFiveMinutes();
Schedule::job(new UpdateSerpApiCreditsCacheJob)->dailyAt('02:00');

// Rescate de backlog no_engagement: solo corre con BACKLOG_RESCUE_ENABLED=true.
Schedule::job(new SendBacklogRescueBatchJob, (string) config('prospecting.backlog_rescue.queue', 'default'))
    ->everyThirtyMinutes()
    ->weekdays()
    ->between((string) config('prospecting.email.send_window_start', '09:00'), (string) config('prospecting.email.send_window_end', '18:00'))
    ->when(fn (): bool => (bool) config('prospecting.backlog_rescue.enabled', false));

// Reproceso de la caida de creditos (7-14 dic) por brevo_backlog: solo corre con OUTAGE_REPROCESS_ENABLED=true.
Schedule::job(new SendOutageReprocessBatchJob, (string) config('prospecting.outage_reprocess.queue', 'default'))
    ->everyFifteenMinutes()
    ->weekdays()
    ->between((string) config('prospecting.email.send_window_start', '09:00'), (string) config('prospecting.email.send_window_end', '18:00'))
    ->when(fn (): bool => (bool) config('prospecting.outage_reprocess.enabled', false));
