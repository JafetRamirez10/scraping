<?php

declare(strict_types=1);

return [
    'scrape' => [
        'target_per_category' => (int) env('SCRAPE_TARGET_PER_CATEGORY', 10),
        'interval_days' => (int) env('SCRAPE_INTERVAL_DAYS', 2),
        'delay_seconds' => (int) env('SCRAPE_DELAY_SECONDS', 3),
        'website_timeout' => (int) env('SCRAPE_WEBSITE_TIMEOUT', 10),
    ],

    'email' => [
        // Interruptor de los envios normales (cuenta MAIL_*). false pausa SendScheduledProspectEmailsJob
        // sin tocar las filas pending; los webhooks y el resto de jobs siguen corriendo.
        'sending_enabled' => filter_var(env('OUTREACH_SENDING_ENABLED', true), FILTER_VALIDATE_BOOL),
        'daily_limit' => (int) env('PROSPECT_DAILY_EMAIL_LIMIT', 300),
        'max_per_domain_per_day' => (int) env('MAX_EMAILS_PER_DOMAIN_PER_DAY', 3),
        'max_per_category_per_day' => (int) env('MAX_EMAILS_PER_CATEGORY_PER_DAY', 10),
        'send_window_start' => env('EMAIL_SEND_WINDOW_START', '09:00'),
        'send_window_end' => env('EMAIL_SEND_WINDOW_END', '18:00'),
        'send_days' => array_filter(explode(',', env('EMAIL_SEND_DAYS', 'mon,tue,wed,thu,fri'))),
        'mailrush_max_per_window' => (int) env('MAILRUSH_MAX_PER_WINDOW', 100),
        'mailrush_window_seconds' => (int) env('MAILRUSH_WINDOW_SECONDS', 300),
        // Circuit breaker del envio normal: solo hard_bounce, misma ventana y muestra minima
        // que el reproceso de la caida. El umbral por defecto es 6%.
        'hard_bounce_rate_stop' => (float) env('OUTREACH_HARD_BOUNCE_STOP', 0.06),
        'breaker_min_sample' => (int) env('OUTREACH_BREAKER_MIN_SAMPLE', 100),
        'breaker_window_days' => (int) env('OUTREACH_BREAKER_WINDOW_DAYS', 14),
    ],

    // Gate fail-closed: ningun correo de prospecto sale sin decision approved* vigente
    // y heartbeat smtpverify de menos de 45 minutos. Encendido salvo EMAIL_VERIFICATION_GATE_ENABLED=false.
    'verification' => [
        'enabled' => filter_var(env('EMAIL_VERIFICATION_GATE_ENABLED', true), FILTER_VALIDATE_BOOL),
        'catch_all_daily_limit' => (int) env('EMAIL_VERIFICATION_CATCH_ALL_DAILY_LIMIT', 10),
        'internal_allowlist' => array_values(array_filter(array_map('trim', explode(',', (string) env('EMAIL_VERIFICATION_INTERNAL_ALLOWLIST', ''))))),
        'alert_email' => env('VERIFIER_ALERT_EMAIL', env('REPLY_ALERT_EMAIL', '')),
    ],

    'sequence' => [
        'activate_discovered_batch' => (int) env('ACTIVATE_DISCOVERED_BATCH', 50),
        'step2_schedule_business_days_after_step1' => (int) env('STEP2_SCHEDULE_BUSINESS_DAYS_AFTER_STEP1', 4),
        'step3_schedule_days_after_step2' => (int) env('STEP3_SCHEDULE_DAYS_AFTER_STEP2', 7),
        // Claves legacy mantenidas por compatibilidad (el seguimiento ya no depende de aperturas/clics).
        'step1_open_window_days' => (int) env('STEP1_OPEN_WINDOW_DAYS', 5),
        'step2_schedule_days_after_open' => (int) env('STEP2_SCHEDULE_DAYS_AFTER_OPEN', 5),
        'step2_engagement_window_days' => (int) env('STEP2_ENGAGEMENT_WINDOW_DAYS', 7),
    ],

    // Rescate de secuencias cerradas por no_engagement con la cuenta Brevo secundaria.
    // Pausado salvo BACKLOG_RESCUE_ENABLED=true.
    'backlog_rescue' => [
        'enabled' => filter_var(env('BACKLOG_RESCUE_ENABLED', false), FILTER_VALIDATE_BOOL),
        'mailer' => 'brevo_backlog',
        'from_address' => env('BREVO_BACKLOG_FROM', 'soporte@jramirezr.com'),
        'from_name' => env('BREVO_BACKLOG_FROM_NAME', env('MAIL_FROM_NAME')),
        'daily_limit' => (int) env('BACKLOG_RESCUE_DAILY_LIMIT', 25),
        'batch_size' => (int) env('BACKLOG_RESCUE_BATCH_SIZE', 5),
        'max_age_days' => (int) env('BACKLOG_RESCUE_MAX_AGE_DAYS', 60),
        'bounce_rate_stop' => (float) env('BACKLOG_RESCUE_BOUNCE_STOP', 0.03),
        'spam_rate_stop' => (float) env('BACKLOG_RESCUE_SPAM_STOP', 0.001),
        'breaker_min_sample' => (int) env('BACKLOG_RESCUE_MIN_SAMPLE', 20),
        'breaker_window_days' => (int) env('BACKLOG_RESCUE_BREAKER_WINDOW_DAYS', 14),
        'queue' => env('BACKLOG_RESCUE_QUEUE', 'default'),
    ],

    // Reproceso de la caida de creditos de la cuenta principal (7-12 dic 2026): reenvia por
    // brevo_backlog los "sent" no entregados (cohorte A) y los pending desde pending_since (cohorte B).
    // Pausado salvo OUTAGE_REPROCESS_ENABLED=true; tope diario por app con OUTAGE_REPROCESS_DAILY_LIMIT.
    'outage_reprocess' => [
        'enabled' => filter_var(env('OUTAGE_REPROCESS_ENABLED', false), FILTER_VALIDATE_BOOL),
        'mailer' => 'brevo_backlog',
        'from_address' => env('BREVO_BACKLOG_FROM', 'soporte@jramirezr.com'),
        'from_name' => env('BREVO_BACKLOG_FROM_NAME', env('MAIL_FROM_NAME')),
        'daily_limit' => (int) env('OUTAGE_REPROCESS_DAILY_LIMIT', 0),
        'batch_size' => (int) env('OUTAGE_REPROCESS_BATCH_SIZE', 5),
        'sent_since' => env('OUTAGE_REPROCESS_SENT_SINCE', '2026-12-08 00:00:00'),
        'sent_until' => env('OUTAGE_REPROCESS_SENT_UNTIL', '2026-12-12 23:59:59'),
        'pending_since' => env('OUTAGE_REPROCESS_PENDING_SINCE', '2026-12-13 00:00:00'),
        'bounce_rate_stop' => (float) env('OUTAGE_REPROCESS_BOUNCE_STOP', 0.03),
        'spam_rate_stop' => (float) env('OUTAGE_REPROCESS_SPAM_STOP', 0.001),
        'breaker_min_sample' => (int) env('OUTAGE_REPROCESS_MIN_SAMPLE', 100),
        'breaker_window_days' => (int) env('OUTAGE_REPROCESS_BREAKER_WINDOW_DAYS', 14),
        'queue' => env('OUTAGE_REPROCESS_QUEUE', 'default'),
    ],
];
