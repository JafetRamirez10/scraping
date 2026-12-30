<?php

declare(strict_types=1);

namespace App\Actions\Prospecting;

use App\Mail\TemplateTestMail;
use App\Models\EmailTemplate;
use App\Models\Prospect;
use App\Services\Mail\OutboundMailer;
use App\Services\Prospecting\EmailVerificationGate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class SendDeepSeekTestEmailAction
{
    public function __construct(
        private readonly PersonalizeProspectEmailAction $personalizeProspectEmail,
        private readonly OutboundMailer $outboundMailer,
        private readonly EmailVerificationGate $verificationGate,
    ) {}

    /**
     * @return array{personalized_by_ai: bool, subject: string}
     */
    public function execute(EmailTemplate $template, Prospect $prospect, string $recipientEmail): array
    {
        if ((string) config('services.deepseek.key') === '') {
            throw ValidationException::withMessages([
                'email' => 'Falta DEEPSEEK_API_KEY en el .env del servidor.',
            ]);
        }

        if (! $this->verificationGate->allowsTestSend($recipientEmail)) {
            throw ValidationException::withMessages([
                'email' => 'El verificador no aprobó este correo, o solo se permiten direcciones internas de prueba.',
            ]);
        }

        $prospect->loadMissing('category');

        $rendered = $this->personalizeProspectEmail->personalize(
            prospect: $prospect,
            template: $template,
            step: (int) $template->step,
            force: true,
        );

        try {
            $subject = '[PRUEBA IA] '.$rendered['subject'];

            $this->outboundMailer->send(
                mailable: new TemplateTestMail(
                    subjectLine: $subject,
                    htmlBody: $rendered['body_html'],
                    textBody: $rendered['body_text'],
                ),
                toEmail: $recipientEmail,
                toName: null,
                subject: $subject,
                html: $rendered['body_html'],
                text: $rendered['body_text'],
            );
        } catch (Throwable $exception) {
            Log::error('DeepSeek test email send failed', [
                'template_id' => $template->id,
                'prospect_id' => $prospect->id,
                'error' => $exception->getMessage(),
            ]);

            throw ValidationException::withMessages([
                'email' => 'No se pudo enviar el correo de prueba. Verifica el proveedor activo en MAIL_PROVIDER.',
            ]);
        }

        return [
            'personalized_by_ai' => $rendered['personalized_by_ai'],
            'subject' => $rendered['subject'],
        ];
    }
}
