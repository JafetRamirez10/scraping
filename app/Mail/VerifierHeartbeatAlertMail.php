<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class VerifierHeartbeatAlertMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly bool $recovered,
    ) {
        $this->mailer = 'smtp_alert';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(
                (string) config('mail.alert.from.address'),
                (string) config('mail.alert.from.name'),
            ),
            subject: $this->recovered
                ? 'Verificador SMTP recuperado'
                : 'Verificador SMTP sin heartbeat',
        );
    }

    public function content(): Content
    {
        $text = $this->recovered
            ? 'El verificador smtpverify volvió a latir. El envío de prospección puede reanudarse para direcciones aprobadas.'
            : 'El verificador smtpverify no late desde hace más de 45 minutos. Los envíos de prospección quedan retenidos.';

        return new Content(
            htmlString: nl2br(e($text)),
            text: 'mail.prospect-text',
            with: [
                'textBody' => $text,
            ],
        );
    }
}
