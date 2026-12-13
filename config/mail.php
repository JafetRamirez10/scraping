<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Mailer
    |--------------------------------------------------------------------------
    |
    | This option controls the default mailer that is used to send all email
    | messages unless another mailer is explicitly specified when sending
    | the message. All additional mailers can be configured within the
    | "mailers" array. Examples of each type of mailer are provided.
    |
    */

    'default' => env('MAIL_MAILER', 'log'),

    /*
    | Proveedor de envío de prospección.
    | brevo: SMTP ya configurado. mailrush: API de MailRush.io.
    */
    'provider' => env('MAIL_PROVIDER', 'brevo'),

    /*
    |--------------------------------------------------------------------------
    | Mailer Configurations
    |--------------------------------------------------------------------------
    |
    | Here you may configure all of the mailers used by your application plus
    | their respective settings. Several examples have been configured for
    | you and you are free to add your own as your application requires.
    |
    | Laravel supports a variety of mail "transport" drivers that can be used
    | when delivering an email. You may specify which one you're using for
    | your mailers below. You may also add additional mailers if needed.
    |
    | Supported: "smtp", "sendmail", "mailgun", "ses", "ses-v2",
    |            "postmark", "resend", "log", "array",
    |            "failover", "roundrobin"
    |
    */

    'mailers' => [

        'smtp' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME') ?: (env('MAIL_ENCRYPTION') === 'ssl' ? 'smtps' : 'smtp'),
            'url' => env('MAIL_URL'),
            'host' => env('MAIL_HOST', '127.0.0.1'),
            'port' => env('MAIL_PORT', 2525),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
            // Brevo redirige a servidores regionales con CN distinto al host SMTP.
            'verify_peer' => filter_var(env('MAIL_VERIFY_PEER', false), FILTER_VALIDATE_BOOL),
        ],

        'smtp_alert' => [
            'transport' => 'smtp',
            'scheme' => env('SMTP_ALERT_SCHEME') ?: ((env('SMTP_ALERT_ENCRYPTION', 'tls') === 'ssl') ? 'smtps' : 'smtp'),
            'host' => env('SMTP_ALERT_HOST'),
            'port' => env('SMTP_ALERT_PORT', 587),
            'username' => env('SMTP_ALERT_USERNAME'),
            'password' => env('SMTP_ALERT_PASSWORD'),
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        // Cuenta Brevo dedicada al rescate de backlog (no_engagement); ver prospecting.backlog_rescue.
        'brevo_backlog' => [
            'transport' => 'smtp',
            'scheme' => env('BREVO_BACKLOG_SMTP_ENCRYPTION', 'tls') === 'ssl' ? 'smtps' : 'smtp',
            'host' => env('BREVO_BACKLOG_SMTP_HOST', 'smtp-relay.brevo.com'),
            'port' => env('BREVO_BACKLOG_SMTP_PORT', 587),
            'username' => env('BREVO_BACKLOG_SMTP_USERNAME'),
            'password' => env('BREVO_BACKLOG_SMTP_PASSWORD'),
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
            'verify_peer' => filter_var(env('MAIL_VERIFY_PEER', false), FILTER_VALIDATE_BOOL),
        ],

        'ses' => [
            'transport' => 'ses',
        ],

        'postmark' => [
            'transport' => 'postmark',
            // 'message_stream_id' => env('POSTMARK_MESSAGE_STREAM_ID'),
            // 'client' => [
            //     'timeout' => 5,
            // ],
        ],

        'resend' => [
            'transport' => 'resend',
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i'),
        ],

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

        'failover' => [
            'transport' => 'failover',
            'mailers' => [
                'smtp',
                'log',
            ],
            'retry_after' => 60,
        ],

        'roundrobin' => [
            'transport' => 'roundrobin',
            'mailers' => [
                'ses',
                'postmark',
            ],
            'retry_after' => 60,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Global "From" Address
    |--------------------------------------------------------------------------
    |
    | You may wish for all emails sent by your application to be sent from
    | the same address. Here you may specify a name and address that is
    | used globally for all emails that are sent by your application.
    |
    */

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'hello@example.com'),
        'name' => env('MAIL_FROM_NAME', env('APP_NAME', 'Laravel')),
    ],

    'alert' => [
        'to' => env('REPLY_ALERT_EMAIL', 'soporte@jramirezr.net'),
        'from' => [
            'address' => env('SMTP_ALERT_FROM_ADDRESS'),
            'name' => env('SMTP_ALERT_FROM_NAME', env('APP_NAME', 'PlanScraping')),
        ],
    ],

];
