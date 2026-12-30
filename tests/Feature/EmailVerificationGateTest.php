<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Prospecting\CheckVerifierHeartbeatAction;
use App\Actions\Prospecting\RunBacklogRescueBatchAction;
use App\Actions\Prospecting\RunOutageReprocessBatchAction;
use App\Actions\Prospecting\SendDeepSeekTestEmailAction;
use App\Actions\Prospecting\SendEmailTemplateTestAction;
use App\Actions\Prospecting\SendProspectEmailAction;
use App\Enums\ProspectEmailStatus;
use App\Enums\ProspectStatus;
use App\Enums\SequenceCancelReason;
use App\Jobs\SendScheduledProspectEmailsJob;
use App\Mail\VerifierHeartbeatAlertMail;
use App\Models\Category;
use App\Models\EmailTemplate;
use App\Models\EmailVerification;
use App\Models\Prospect;
use App\Models\ProspectEmail;
use App\Models\ProspectSequence;
use App\Models\VerifierHeartbeat;
use App\Services\Prospecting\EmailVerificationGate;
use App\Services\Prospecting\OutreachSendGuard;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class EmailVerificationGateTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    private EmailTemplate $template;

    private int $counter = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2027-01-04 10:00:00'));

        config([
            'prospecting.verification.enabled' => true,
            'prospecting.verification.catch_all_daily_limit' => 10,
            'prospecting.verification.internal_allowlist' => ['interno@jramirezr.com'],
            'prospecting.verification.alert_email' => 'alertas@jramirezr.net',
            'prospecting.email.daily_limit' => 280,
            'prospecting.email.max_per_domain_per_day' => 1000,
            'prospecting.email.sending_enabled' => true,
            'mail.provider' => 'brevo',
            'mail.default' => 'array',
            'mail.from.address' => 'soporte@jramirezr.com',
            'mail.from.name' => 'Soporte',
            'mail.mailers.smtp_alert.host' => 'smtp.alert.test',
            'mail.alert.from.address' => 'soporte@jramirezr.com',
            'mail.alert.to' => 'soporte@jramirezr.net',
        ]);

        $this->category = Category::query()->create([
            'name' => 'Gate',
            'slug' => 'gate',
            'search_query' => 'gate',
        ]);
        $this->template = EmailTemplate::query()->create([
            'name' => 'Paso 1',
            'step' => 1,
            'subject' => 'Asunto',
            'body_html' => '<p>Hola</p>',
            'body_text' => 'Hola',
            'is_active' => true,
        ]);
        EmailTemplate::query()->create([
            'name' => 'Paso 2',
            'step' => 2,
            'subject' => 'Asunto 2',
            'body_html' => '<p>Hola 2</p>',
            'body_text' => 'Hola 2',
            'is_active' => true,
        ]);

        $this->beat();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_schema_matches_the_verifier_contract(): void
    {
        $this->assertTrue(Schema::hasTable('email_verifications'));
        $this->assertTrue(Schema::hasTable('verifier_heartbeats'));

        foreach (['id', 'email', 'result', 'reason', 'smtp_code', 'decision', 'checked_at', 'expires_at', 'created_at', 'updated_at'] as $column) {
            $this->assertTrue(Schema::hasColumn('email_verifications', $column), $column);
        }

        $this->assertTrue(Schema::hasColumn('verifier_heartbeats', 'name'));
        $this->assertTrue(Schema::hasColumn('verifier_heartbeats', 'beat_at'));
        $this->assertFalse(Schema::hasColumn('verifier_heartbeats', 'created_at'));

        $email = collect(Schema::getColumns('email_verifications'))->firstWhere('name', 'email');
        $decision = collect(Schema::getColumns('email_verifications'))->firstWhere('name', 'decision');
        $this->assertNotNull($email);
        $this->assertTrue((bool) ($email['nullable'] ?? false) === false);
        $this->assertSame('decision', $decision['name'] ?? null);
    }

    public function test_gate_defaults_to_enabled(): void
    {
        $source = (string) file_get_contents(config_path('prospecting.php'));

        $this->assertStringContainsString("env('EMAIL_VERIFICATION_GATE_ENABLED', true)", $source);
        $this->assertStringContainsString("env('EMAIL_VERIFICATION_CATCH_ALL_DAILY_LIMIT', 10)", $source);
        $this->assertTrue((bool) config('prospecting.verification.enabled'));
    }

    public function test_approved_unexpired_address_with_fresh_heartbeat_can_send(): void
    {
        $email = $this->pending('Lead@Empresa.COM');
        $this->verify('lead@empresa.com', 'approved');

        $this->assertTrue(app(SendProspectEmailAction::class)->execute($email));
        $this->assertSame(ProspectEmailStatus::Sent, $email->fresh()->status);
    }

    public function test_missing_verification_holds_without_consuming_attempts_or_quota(): void
    {
        $email = $this->pending('hold@empresa.com');
        $email->update(['send_attempts' => 1]);

        $this->assertFalse(app(SendProspectEmailAction::class)->execute($email->fresh()));

        $email->refresh();
        $this->assertSame(ProspectEmailStatus::Pending, $email->status);
        $this->assertSame(1, $email->send_attempts);
        $this->assertNull($email->error_message);
        $this->assertSame(0, app(OutreachSendGuard::class)->sentToday());
    }

    public function test_expired_blocked_and_stale_heartbeat_all_hold(): void
    {
        $expired = $this->pending('expired@empresa.com');
        $this->verify('expired@empresa.com', 'approved', expiresAt: Carbon::now('UTC')->subMinute());

        $blocked = $this->pending('blocked@empresa.com');
        $this->verify('blocked@empresa.com', 'blocked');

        $this->assertFalse(app(SendProspectEmailAction::class)->execute($expired));
        $this->assertFalse(app(SendProspectEmailAction::class)->execute($blocked));

        $this->beat(Carbon::now('UTC')->subMinutes(46));
        $stale = $this->pending('stale@empresa.com');
        $this->verify('stale@empresa.com', 'approved');
        $this->assertFalse(app(SendProspectEmailAction::class)->execute($stale));

        $this->assertSame(ProspectEmailStatus::Pending, $expired->fresh()->status);
        $this->assertSame(ProspectEmailStatus::Pending, $blocked->fresh()->status);
        $this->assertSame(ProspectEmailStatus::Pending, $stale->fresh()->status);
    }

    public function test_missing_table_holds_fail_closed(): void
    {
        $email = $this->pending('missing-table@empresa.com');
        Schema::drop('email_verifications');

        $this->assertFalse(app(SendProspectEmailAction::class)->execute($email));
        $this->assertSame(ProspectEmailStatus::Pending, $email->fresh()->status);
        $this->assertSame(0, (int) $email->fresh()->send_attempts);
    }

    public function test_held_email_does_not_block_an_approved_email_behind_it(): void
    {
        config(['prospecting.email.daily_limit' => 10]);

        $held = $this->pending('held-first@empresa.com', scheduledAt: now()->subHours(2));
        $approved = $this->pending('ok-second@empresa.com', scheduledAt: now()->subHour());
        $this->verify('ok-second@empresa.com', 'approved_unknown');

        dispatch_sync(new SendScheduledProspectEmailsJob);

        $this->assertSame(ProspectEmailStatus::Pending, $held->fresh()->status);
        $this->assertSame(ProspectEmailStatus::Sent, $approved->fresh()->status);
    }

    public function test_follow_up_and_retry_also_require_approval(): void
    {
        $followUp = $this->pending('follow@empresa.com', step: 2);
        $followUp->update(['send_attempts' => 1, 'error_message' => 'Send failed']);

        $this->assertFalse(app(SendProspectEmailAction::class)->execute($followUp->fresh()));
        $this->assertSame(1, $followUp->fresh()->send_attempts);

        $this->verify('follow@empresa.com', 'approved_catch_all');
        $this->assertTrue(app(SendProspectEmailAction::class)->execute($followUp->fresh()));
        $this->assertSame(ProspectEmailStatus::Sent, $followUp->fresh()->status);
    }

    public function test_mailrush_send_is_also_gated(): void
    {
        config([
            'mail.provider' => 'mailrush',
            'mail.from.address' => 'soporte@jramirezr.com',
            'services.mailrush.api_key' => 'test-key',
            'services.mailrush.base_url' => 'https://app2.mailrush.io/api/v2',
        ]);
        Http::fake([
            'https://app2.mailrush.io/api/v2/email' => Http::response(['success' => true, 'messageId' => '<mr@mailrush>']),
        ]);

        $held = $this->pending('mr-hold@empresa.com');
        $this->assertFalse(app(SendProspectEmailAction::class)->execute($held));
        Http::assertNothingSent();

        $ok = $this->pending('mr-ok@empresa.com');
        $this->verify('mr-ok@empresa.com', 'approved');
        $this->assertTrue(app(SendProspectEmailAction::class)->execute($ok));
        Http::assertSentCount(1);
    }

    public function test_catch_all_first_step_cap_is_ten_across_sends(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $email = $this->pending("catch{$i}@empresa.com");
            $this->verify("catch{$i}@empresa.com", 'approved_catch_all');
            $this->assertTrue(app(SendProspectEmailAction::class)->execute($email));
        }

        $eleventh = $this->pending('catch10@empresa.com');
        $this->verify('catch10@empresa.com', 'approved_catch_all');
        $this->assertFalse(app(SendProspectEmailAction::class)->execute($eleventh));
        $this->assertSame(ProspectEmailStatus::Pending, $eleventh->fresh()->status);

        $approved = $this->pending('plain@empresa.com');
        $this->verify('plain@empresa.com', 'approved');
        $this->assertTrue(app(SendProspectEmailAction::class)->execute($approved));
        $this->assertSame(10, app(EmailVerificationGate::class)->catchAllFirstStepSentToday());
    }

    public function test_outage_reprocess_hold_does_not_abort_the_batch(): void
    {
        config([
            'prospecting.outage_reprocess.enabled' => true,
            'prospecting.outage_reprocess.daily_limit' => 10,
            'prospecting.outage_reprocess.batch_size' => 5,
            'prospecting.outage_reprocess.breaker_min_sample' => 100,
            'mail.mailers.brevo_backlog' => ['transport' => 'array'],
            'prospecting.outage_reprocess.from_address' => 'soporte@jramirezr.com',
        ]);

        $held = $this->outageSent('held-outage@empresa.com', '2026-12-09 10:00:00');
        $approved = $this->outageSent('ok-outage@empresa.com', '2026-12-09 11:00:00');
        $this->verify('ok-outage@empresa.com', 'approved');

        $report = app(RunOutageReprocessBatchAction::class)->execute();

        $this->assertSame(1, $report['sent']);
        $this->assertSame(1, $report['held']);
        $this->assertSame(0, $report['failed']);
        $this->assertNull($held->fresh()->reprocessed_at);
        $this->assertNotNull($approved->fresh()->reprocessed_at);
    }

    public function test_backlog_rescue_skips_held_and_sends_the_approved_candidate(): void
    {
        config([
            'prospecting.backlog_rescue.enabled' => true,
            'prospecting.backlog_rescue.batch_size' => 1,
            'prospecting.backlog_rescue.daily_limit' => 5,
            'prospecting.backlog_rescue.max_age_days' => 60,
            'mail.mailers.brevo_backlog' => ['transport' => 'array'],
            'prospecting.backlog_rescue.from_address' => 'soporte@jramirezr.com',
        ]);

        $held = $this->closedSequence('held-backlog@empresa.com');
        $approved = $this->closedSequence('ok-backlog@empresa.com');
        $this->verify('ok-backlog@empresa.com', 'approved');

        $report = app(RunBacklogRescueBatchAction::class)->execute();

        $this->assertSame(1, $report['sent']);
        $this->assertGreaterThanOrEqual(1, $report['held']);
        $this->assertSame(0, ProspectEmail::query()->where('prospect_id', $held->prospect_id)->where('status', ProspectEmailStatus::Sent)->where('step', 2)->count());
        $this->assertSame(1, ProspectEmail::query()->where('prospect_id', $approved->prospect_id)->where('step', 2)->where('status', ProspectEmailStatus::Sent)->count());
    }

    public function test_panel_test_sends_require_approval_or_internal_allowlist(): void
    {
        Mail::fake();

        try {
            app(SendEmailTemplateTestAction::class)->execute($this->template, 'nadie@empresa.com');
            $this->fail('Expected validation exception');
        } catch (ValidationException) {
            Mail::assertNothingSent();
        }

        $this->verify('aprobado@empresa.com', 'approved');
        app(SendEmailTemplateTestAction::class)->execute($this->template, 'aprobado@empresa.com');
        app(SendEmailTemplateTestAction::class)->execute($this->template, 'interno@jramirezr.com');

        config(['services.deepseek.key' => 'test-key']);
        $prospect = Prospect::query()->create([
            'category_id' => $this->category->id,
            'company_name' => 'Empresa',
            'email' => 'prospecto@empresa.com',
            'email_quality' => 'high',
            'status' => ProspectStatus::InSequence,
        ]);

        try {
            app(SendDeepSeekTestEmailAction::class)->execute($this->template, $prospect, 'otro@empresa.com');
            $this->fail('Expected validation exception');
        } catch (ValidationException) {
            // held
        }

        app(SendDeepSeekTestEmailAction::class)->execute($this->template, $prospect, 'interno@jramirezr.com');
        Mail::assertSentCount(3);
    }

    public function test_stale_heartbeat_alerts_once_and_again_on_recovery(): void
    {
        Mail::fake();
        Cache::flush();

        $this->beat(Carbon::now('UTC')->subMinutes(46));
        app(CheckVerifierHeartbeatAction::class)->execute();
        app(CheckVerifierHeartbeatAction::class)->execute();

        Mail::assertSent(VerifierHeartbeatAlertMail::class, 1);
        Mail::assertSent(VerifierHeartbeatAlertMail::class, fn (VerifierHeartbeatAlertMail $mail): bool => $mail->recovered === false);

        $this->beat();
        app(CheckVerifierHeartbeatAction::class)->execute();
        app(CheckVerifierHeartbeatAction::class)->execute();

        Mail::assertSent(VerifierHeartbeatAlertMail::class, 2);
        Mail::assertSent(VerifierHeartbeatAlertMail::class, fn (VerifierHeartbeatAlertMail $mail): bool => $mail->recovered === true);
    }

    public function test_heartbeat_alert_is_skipped_quietly_when_unconfigured(): void
    {
        Mail::fake();
        config(['prospecting.verification.alert_email' => '']);
        $this->beat(Carbon::now('UTC')->subMinutes(46));

        app(CheckVerifierHeartbeatAction::class)->execute();

        Mail::assertNothingSent();
    }

    public function test_smtp_alert_notifications_are_exempt_from_the_gate(): void
    {
        Mail::fake();
        $this->beat(Carbon::now('UTC')->subMinutes(46));

        app(CheckVerifierHeartbeatAction::class)->execute();

        Mail::assertSent(VerifierHeartbeatAlertMail::class, fn (VerifierHeartbeatAlertMail $mail): bool => $mail->mailer === 'smtp_alert');
    }

    private function pending(string $email, int $step = 1, mixed $scheduledAt = null): ProspectEmail
    {
        $this->counter++;

        $prospect = Prospect::query()->create([
            'category_id' => $this->category->id,
            'company_name' => 'Empresa '.$this->counter,
            'email' => $email,
            'email_quality' => 'high',
            'status' => ProspectStatus::InSequence,
        ]);
        $sequence = ProspectSequence::query()->create([
            'prospect_id' => $prospect->id,
            'current_step' => max(0, $step - 1),
            'started_at' => now()->subDays(8),
        ]);

        if ($step > 1) {
            ProspectEmail::query()->create([
                'prospect_id' => $prospect->id,
                'prospect_sequence_id' => $sequence->id,
                'email_template_id' => $this->template->id,
                'step' => 1,
                'scheduled_at' => now()->subDays(6),
                'sent_at' => now()->subDays(6),
                'status' => ProspectEmailStatus::Sent,
            ]);
        }

        $template = EmailTemplate::query()->where('step', $step)->firstOrFail();

        return ProspectEmail::query()->create([
            'prospect_id' => $prospect->id,
            'prospect_sequence_id' => $sequence->id,
            'email_template_id' => $template->id,
            'step' => $step,
            'scheduled_at' => $scheduledAt ?? now()->subHour(),
            'status' => ProspectEmailStatus::Pending,
        ]);
    }

    private function outageSent(string $email, string $sentAt): ProspectEmail
    {
        $row = $this->pending($email);
        $row->update([
            'status' => ProspectEmailStatus::Sent,
            'scheduled_at' => $sentAt,
            'sent_at' => $sentAt,
            'rendered_subject' => 'Asunto exacto',
            'rendered_body_html' => '<p>Cuerpo exacto</p>',
            'rendered_body_text' => 'Cuerpo exacto',
        ]);

        return $row->fresh(['prospect', 'sequence']);
    }

    private function closedSequence(string $email): ProspectSequence
    {
        $prospect = Prospect::query()->create([
            'category_id' => $this->category->id,
            'company_name' => 'Cerrada',
            'email' => $email,
            'email_quality' => 'high',
            'status' => ProspectStatus::NoEngagement,
        ]);
        $sequence = ProspectSequence::query()->create([
            'prospect_id' => $prospect->id,
            'current_step' => 1,
            'started_at' => now()->subDays(20),
            'cancelled_at' => now()->subDays(10),
            'completed_at' => now()->subDays(10),
            'cancel_reason' => SequenceCancelReason::NoEngagement,
        ]);
        ProspectEmail::query()->create([
            'prospect_id' => $prospect->id,
            'prospect_sequence_id' => $sequence->id,
            'email_template_id' => $this->template->id,
            'step' => 1,
            'scheduled_at' => now()->subDays(20),
            'sent_at' => now()->subDays(20),
            'status' => ProspectEmailStatus::Sent,
        ]);

        return $sequence;
    }

    private function verify(string $email, string $decision, ?Carbon $expiresAt = null): void
    {
        EmailVerification::query()->updateOrCreate(
            ['email' => strtolower(trim($email))],
            [
                'result' => $decision,
                'reason' => null,
                'smtp_code' => '250',
                'decision' => $decision,
                'checked_at' => Carbon::now('UTC')->toDateTimeString(),
                'expires_at' => ($expiresAt ?? Carbon::now('UTC')->addDay())->toDateTimeString(),
            ],
        );
    }

    private function beat(?Carbon $beatAt = null): void
    {
        VerifierHeartbeat::query()->updateOrCreate(
            ['name' => 'smtpverify'],
            ['beat_at' => ($beatAt ?? Carbon::now('UTC'))->toDateTimeString()],
        );
    }
}
