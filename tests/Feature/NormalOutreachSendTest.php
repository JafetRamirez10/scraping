<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ProspectEmailStatus;
use App\Enums\ProspectStatus;
use App\Jobs\SendScheduledProspectEmailsJob;
use App\Models\Category;
use App\Models\DailyEmailStat;
use App\Models\EmailTemplate;
use App\Models\ProcessedWebhookEvent;
use App\Models\Prospect;
use App\Models\ProspectEmail;
use App\Models\ProspectSequence;
use App\Services\Prospecting\OutreachSendGuard;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class NormalOutreachSendTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    private EmailTemplate $stepOne;

    private EmailTemplate $stepTwo;

    private int $counter = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2027-01-04 09:00:00'));

        config([
            'mail.provider' => 'brevo',
            'mail.default' => 'array',
            'mail.from.address' => 'soporte@jramirezr.com',
            'mail.from.name' => 'Soporte',
            'prospecting.email.sending_enabled' => true,
            'prospecting.email.daily_limit' => 280,
            'prospecting.email.max_per_domain_per_day' => 1000,
            'prospecting.email.send_window_start' => '09:00',
            'prospecting.email.send_window_end' => '18:00',
            'prospecting.email.send_days' => ['mon', 'tue', 'wed', 'thu', 'fri'],
            'prospecting.email.hard_bounce_rate_stop' => 0.06,
            'prospecting.email.breaker_min_sample' => 100,
            'prospecting.email.breaker_window_days' => 14,
            'prospecting.outage_reprocess.enabled' => false,
        ]);

        $this->category = Category::query()->create([
            'name' => 'Normal',
            'slug' => 'normal-send',
            'search_query' => 'normal',
        ]);
        $this->stepOne = EmailTemplate::query()->create([
            'name' => 'Paso 1',
            'step' => 1,
            'subject' => 'Asunto 1',
            'body_html' => '<p>Hola 1</p>',
            'body_text' => 'Hola 1',
            'is_active' => true,
        ]);
        $this->stepTwo = EmailTemplate::query()->create([
            'name' => 'Paso 2',
            'step' => 2,
            'subject' => 'Asunto 2',
            'body_html' => '<p>Hola 2</p>',
            'body_text' => 'Hola 2',
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_normal_brevo_send_stores_provider_message_id(): void
    {
        $email = $this->pending(step: 1, scheduledAt: now()->subHour());

        dispatch_sync(new SendScheduledProspectEmailsJob);

        $email->refresh();
        $this->assertSame(ProspectEmailStatus::Sent, $email->status);
        $this->assertNotEmpty($email->provider_message_id);
    }

    public function test_daily_cap_counts_every_email_sent_today_and_stops_at_the_env_limit(): void
    {
        config(['prospecting.email.daily_limit' => 2]);
        Carbon::setTestNow(Carbon::parse('2027-01-04 18:00:00'));

        $already = $this->sentToday();
        DailyEmailStat::query()->create([
            'date' => today(),
            'sent_count' => 1,
            'failed_count' => 0,
            'bounced_count' => 0,
            'complaint_count' => 0,
        ]);

        $first = $this->pending(step: 1, scheduledAt: now()->subHours(3));
        $second = $this->pending(step: 1, scheduledAt: now()->subHours(2));
        $third = $this->pending(step: 1, scheduledAt: now()->subHour());

        dispatch_sync(new SendScheduledProspectEmailsJob);

        $this->assertSame(ProspectEmailStatus::Sent, $first->fresh()->status);
        $this->assertSame(ProspectEmailStatus::Pending, $second->fresh()->status);
        $this->assertSame(ProspectEmailStatus::Pending, $third->fresh()->status);
        $this->assertSame(ProspectEmailStatus::Sent, $already->fresh()->status);
        $this->assertSame(2, app(OutreachSendGuard::class)->sentToday());
    }

    public function test_hourly_pacing_can_reach_a_cap_of_280_inside_the_9_to_18_window(): void
    {
        $guard = app(OutreachSendGuard::class);
        $planned = 0;

        foreach (range(9, 18) as $hour) {
            Carbon::setTestNow(Carbon::parse(sprintf('2027-01-04 %02d:00:00', $hour)));
            $allowance = $guard->allowanceThisRun();
            $planned += $allowance;

            for ($i = 0; $i < $allowance; $i++) {
                $this->sentToday();
            }
        }

        $this->assertSame(280, $planned);
        $this->assertSame(280, $guard->sentToday());
        $this->assertSame(0, $guard->remainingToday());
    }

    public function test_hourly_pacing_does_not_dump_the_whole_daily_cap_on_the_first_tick(): void
    {
        config(['prospecting.email.daily_limit' => 280]);

        for ($i = 0; $i < 40; $i++) {
            $this->pending(step: 1, scheduledAt: now()->subMinutes(40 - $i));
        }

        dispatch_sync(new SendScheduledProspectEmailsJob);

        $this->assertSame(28, ProspectEmail::query()->where('step', 1)->where('status', ProspectEmailStatus::Sent)->count());
        $this->assertSame(12, ProspectEmail::query()->where('step', 1)->where('status', ProspectEmailStatus::Pending)->count());
    }

    public function test_pending_follow_ups_from_outage_reprocess_are_sent_oldest_first_without_duplicates(): void
    {
        // Limit 10 over 10 hourly ticks leaves an allowance of 1 on the first tick,
        // which is enough to prove oldest-first without sending both at once.
        config(['prospecting.email.daily_limit' => 10]);

        $newer = $this->pending(step: 2, scheduledAt: now()->subHour(), reprocessedStepOne: true);
        $older = $this->pending(step: 2, scheduledAt: now()->subHours(5), reprocessedStepOne: true);

        dispatch_sync(new SendScheduledProspectEmailsJob);

        $this->assertSame(ProspectEmailStatus::Sent, $older->fresh()->status);
        $this->assertSame(ProspectEmailStatus::Pending, $newer->fresh()->status);

        dispatch_sync(new SendScheduledProspectEmailsJob);

        $this->assertSame(ProspectEmailStatus::Pending, $newer->fresh()->status);

        Carbon::setTestNow(Carbon::parse('2027-01-04 10:00:00'));
        dispatch_sync(new SendScheduledProspectEmailsJob);
        dispatch_sync(new SendScheduledProspectEmailsJob);

        $this->assertSame(ProspectEmailStatus::Sent, $newer->fresh()->status);
        $this->assertSame(1, ProspectEmail::query()->where('prospect_sequence_id', $older->prospect_sequence_id)->where('step', 2)->count());
        $this->assertSame(1, ProspectEmail::query()->where('prospect_sequence_id', $newer->prospect_sequence_id)->where('step', 2)->count());
        $this->assertSame(2, ProspectEmail::query()->where('step', 2)->where('status', ProspectEmailStatus::Sent)->count());
    }

    public function test_hard_bounce_breaker_trips_above_100_sends_and_6_percent_and_leaves_pending(): void
    {
        Log::spy();

        $this->seedSentWithHardBounces(sent: 100, hardBounces: 7);
        $pending = $this->pending(step: 1, scheduledAt: now()->subHour());

        $circuit = app(OutreachSendGuard::class)->circuitStatus();
        $this->assertTrue($circuit['tripped']);
        $this->assertSame('bounce_rate', $circuit['reason']);

        dispatch_sync(new SendScheduledProspectEmailsJob);

        $this->assertSame(ProspectEmailStatus::Pending, $pending->fresh()->status);
        $this->assertNull($pending->fresh()->error_message);
        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
            return $message === 'Normal outreach stopped by hard-bounce circuit breaker'
                && ($context['tripped'] ?? false) === true;
        })->once();
    }

    public function test_hard_bounce_breaker_does_not_trip_at_or_below_6_percent(): void
    {
        $this->seedSentWithHardBounces(sent: 100, hardBounces: 6);
        $pending = $this->pending(step: 1, scheduledAt: now()->subHour());

        $this->assertFalse(app(OutreachSendGuard::class)->circuitStatus()['tripped']);

        dispatch_sync(new SendScheduledProspectEmailsJob);

        $this->assertSame(ProspectEmailStatus::Sent, $pending->fresh()->status);
    }

    public function test_mailrush_is_not_limited_by_brevo_hourly_pacing(): void
    {
        config([
            'mail.provider' => 'mailrush',
            'prospecting.email.daily_limit' => 280,
            'prospecting.email.mailrush_max_per_window' => 100,
        ]);

        $this->assertSame(280, app(OutreachSendGuard::class)->allowanceThisRun());
    }

    public function test_config_defaults_match_the_requested_breaker_and_daily_cap(): void
    {
        $config = require base_path('config/prospecting.php');

        $this->assertSame(300, $config['email']['daily_limit']);
        $this->assertSame(0.06, $config['email']['hard_bounce_rate_stop']);
        $this->assertSame(100, $config['email']['breaker_min_sample']);
        $this->assertSame(14, $config['email']['breaker_window_days']);
    }

    private function pending(int $step, mixed $scheduledAt, bool $reprocessedStepOne = false): ProspectEmail
    {
        $this->counter++;

        $prospect = Prospect::query()->create([
            'category_id' => $this->category->id,
            'company_name' => 'Empresa '.$this->counter,
            'email' => "lead{$this->counter}@d{$this->counter}.example.org",
            'email_quality' => 'high',
            'status' => ProspectStatus::InSequence,
        ]);
        $sequence = ProspectSequence::query()->create([
            'prospect_id' => $prospect->id,
            'current_step' => $step === 1 ? 0 : 1,
            'started_at' => now()->subDays(10),
        ]);

        if ($reprocessedStepOne) {
            ProspectEmail::query()->create([
                'prospect_id' => $prospect->id,
                'prospect_sequence_id' => $sequence->id,
                'email_template_id' => $this->stepOne->id,
                'step' => 1,
                'scheduled_at' => now()->subDays(8),
                'sent_at' => now()->subDays(8),
                'status' => ProspectEmailStatus::Sent,
                'provider_message_id' => "reprocessed{$this->counter}@jramirezcr.com",
                'reprocessed_at' => now()->subDays(2),
                'reprocess_mailer' => 'brevo_backlog',
            ]);
        }

        return ProspectEmail::query()->create([
            'prospect_id' => $prospect->id,
            'prospect_sequence_id' => $sequence->id,
            'email_template_id' => $step === 1 ? $this->stepOne->id : $this->stepTwo->id,
            'step' => $step,
            'scheduled_at' => $scheduledAt,
            'status' => ProspectEmailStatus::Pending,
        ]);
    }

    private function sentToday(): ProspectEmail
    {
        $email = $this->pending(step: 1, scheduledAt: now()->subHour());
        $email->update([
            'status' => ProspectEmailStatus::Sent,
            'sent_at' => now(),
            'provider_message_id' => 'sent'.$email->id.'@jramirezcr.com',
        ]);

        return $email->fresh();
    }

    private function seedSentWithHardBounces(int $sent, int $hardBounces): void
    {
        for ($i = 0; $i < $sent; $i++) {
            $email = $this->pending(step: 1, scheduledAt: now()->subDays(2));
            $messageId = "hb{$i}@jramirezcr.com";
            $email->update([
                'status' => ProspectEmailStatus::Sent,
                'sent_at' => now()->subDay(),
                'provider_message_id' => $messageId,
            ]);

            if ($i < $hardBounces) {
                ProcessedWebhookEvent::query()->create([
                    'event_key' => 'hard_bounce:<'.$messageId.'>',
                ]);
            }
        }
    }
}
