<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Prospecting\RunOutageReprocessBatchAction;
use App\Actions\Prospecting\SendOutageReprocessEmailAction;
use App\Enums\ProspectEmailStatus;
use App\Enums\ProspectStatus;
use App\Models\Category;
use App\Models\DailyEmailStat;
use App\Models\EmailTemplate;
use App\Models\Prospect;
use App\Models\ProspectEmail;
use App\Models\ProcessedWebhookEvent;
use App\Models\ProspectSequence;
use App\Models\SuppressionListEntry;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OutageReprocessTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    /** @var array<int, EmailTemplate> */
    private array $templates = [];

    private int $counter = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Monday Dec 14 inside the default 09:00-18:00 window.
        Carbon::setTestNow(Carbon::parse('2026-12-14 10:00:00'));

        config([
            'mail.mailers.brevo_backlog' => ['transport' => 'array'],
            'mail.mailers.smtp' => ['transport' => 'array'],
            'prospecting.outage_reprocess.enabled' => true,
            'prospecting.outage_reprocess.mailer' => 'brevo_backlog',
            'prospecting.outage_reprocess.from_address' => 'soporte@jramirezcr.com',
            'prospecting.outage_reprocess.from_name' => 'Soporte',
            'prospecting.outage_reprocess.daily_limit' => 50,
            'prospecting.outage_reprocess.batch_size' => 50,
            'prospecting.outage_reprocess.sent_since' => '2026-12-08 00:00:00',
            'prospecting.outage_reprocess.sent_until' => '2026-12-12 23:59:59',
            'prospecting.outage_reprocess.pending_since' => '2026-12-13 00:00:00',
            'prospecting.outage_reprocess.breaker_min_sample' => 20,
            'prospecting.outage_reprocess.bounce_rate_stop' => 0.03,
            'prospecting.outage_reprocess.spam_rate_stop' => 0.001,
            'prospecting.email.max_per_domain_per_day' => 1000,
        ]);

        $this->category = Category::query()->create(['name' => 'Logística', 'slug' => 'logistica-or', 'search_query' => 'logistica']);

        foreach ([1, 2, 3] as $step) {
            $this->templates[$step] = EmailTemplate::query()->create([
                'name' => 'Paso '.$step,
                'step' => $step,
                'subject' => 'Asunto '.$step,
                'body_html' => '<p>Hola '.$step.'</p>',
                'body_text' => 'Hola '.$step,
                'is_active' => true,
            ]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $email
     * @param  array<string, mixed>  $prospect
     * @param  array<string, mixed>  $sequence
     */
    private function row(array $email, array $prospect = [], array $sequence = []): ProspectEmail
    {
        $this->counter++;
        $step = (int) ($email['step'] ?? 1);

        $p = Prospect::query()->create(array_merge([
            'category_id' => $this->category->id,
            'company_name' => 'Empresa '.$this->counter,
            'email' => "lead{$this->counter}@d{$this->counter}.example.org",
            'email_quality' => 'high',
            'status' => ProspectStatus::InSequence,
        ], $prospect));

        $s = ProspectSequence::query()->create(array_merge([
            'prospect_id' => $p->id,
            'current_step' => $step,
            'started_at' => now()->subDays(10),
        ], $sequence));

        return ProspectEmail::query()->create(array_merge([
            'prospect_id' => $p->id,
            'prospect_sequence_id' => $s->id,
            'email_template_id' => $this->templates[$step]->id,
            'step' => $step,
            'scheduled_at' => now(),
            'status' => ProspectEmailStatus::Pending,
        ], $email));
    }

    /** Cohort A: sent during the outage, never delivered. */
    private function outageSent(string $sentAt = '2026-12-09 10:00:00', array $email = [], array $prospect = [], array $sequence = []): ProspectEmail
    {
        return $this->row(array_merge([
            'status' => ProspectEmailStatus::Sent,
            'scheduled_at' => $sentAt,
            'sent_at' => $sentAt,
            'rendered_subject' => 'Asunto exacto',
            'rendered_body_html' => '<p>Cuerpo exacto</p>',
            'rendered_body_text' => 'Cuerpo exacto',
        ], $email), $prospect, $sequence);
    }

    /** Cohort B: pending scheduled from Dec 14 on. */
    private function pendingRow(string $scheduledAt = '2026-12-14 09:00:00', array $email = [], array $prospect = []): ProspectEmail
    {
        return $this->row(array_merge(['scheduled_at' => $scheduledAt], $email), $prospect);
    }

    /**
     * @return array<int, \Symfony\Component\Mailer\SentMessage>
     */
    private function backlogMessages(): array
    {
        return iterator_to_array(app('mail.manager')->mailer('brevo_backlog')->getSymfonyTransport()->messages());
    }

    private function runBatch(?int $limit = null, bool $dryRun = false): array
    {
        return app(RunOutageReprocessBatchAction::class)->execute($limit, $dryRun);
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        return [
            'emails' => DB::table('prospect_emails')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'sequences' => DB::table('prospect_sequences')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'prospects' => DB::table('prospects')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'stats' => DB::table('daily_email_stats')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    public function test_config_default_keeps_outage_reprocess_paused(): void
    {
        $config = require base_path('config/prospecting.php');

        $this->assertFalse($config['outage_reprocess']['enabled']);
        $this->assertSame('brevo_backlog', $config['outage_reprocess']['mailer']);
        $this->assertTrue($config['email']['sending_enabled']);
    }

    public function test_paused_sends_nothing(): void
    {
        config(['prospecting.outage_reprocess.enabled' => false]);
        $this->outageSent();
        $this->pendingRow();
        $before = $this->snapshot();

        $report = $this->runBatch();

        $this->assertSame('disabled', $report['status']);
        $this->assertSame([], $this->backlogMessages());
        $this->assertSame($before, $this->snapshot());
    }

    public function test_dry_run_counts_cohorts_and_exclusions_without_any_mutation(): void
    {
        $this->outageSent('2026-12-08 09:30:00');
        $this->outageSent('2026-12-12 17:00:00', ['step' => 2]);
        $this->outageSent('2026-12-07 23:59:00'); // before the window
        $this->outageSent('2026-12-09 10:00:00', ['opened_at' => '2026-12-09 11:00:00']);
        $this->outageSent('2026-12-09 10:00:00', ['clicked_at' => '2026-12-09 11:00:00']);
        $this->outageSent('2026-12-09 10:00:00', ['replied_at' => '2026-12-09 11:00:00']);
        $this->outageSent('2026-12-09 10:00:00', [], ['status' => ProspectStatus::Bounced]);
        $this->outageSent('2026-12-09 10:00:00', [], ['status' => ProspectStatus::Unsubscribed]);
        $this->outageSent('2026-12-09 10:00:00', [], ['status' => ProspectStatus::Invalid]);
        $this->outageSent('2026-12-09 10:00:00', [], ['outcome' => 'replied']);
        $this->outageSent('2026-12-09 10:00:00', [], [], ['cancelled_at' => now(), 'cancel_reason' => 'bounce']);
        $this->outageSent('2026-12-09 10:00:00', ['reprocessed_at' => now()->subDay()]);
        $suppressed = $this->outageSent();
        SuppressionListEntry::query()->create(['email' => $suppressed->prospect->email, 'reason' => 'unsubscribe', 'suppressed_at' => now()]);
        $this->outageSent('2026-12-09 10:00:00', [], ['status' => ProspectStatus::NoEngagement], ['cancelled_at' => now(), 'cancel_reason' => 'no_engagement']);

        $this->pendingRow('2026-12-14 09:00:00');
        $this->pendingRow('2026-12-22 09:00:00', ['step' => 3]);
        $this->pendingRow('2026-12-12 09:00:00'); // before pending_since
        $supB = $this->pendingRow('2026-12-14 09:00:00');
        SuppressionListEntry::query()->create(['email' => $supB->prospect->email, 'reason' => 'bounce', 'suppressed_at' => now()]);

        $before = $this->snapshot();
        $this->assertSame(0, Artisan::call('prospecting:outage-reprocess', ['--dry-run' => true]));
        $output = Artisan::output();
        $report = $this->runBatch(null, true);

        $this->assertSame($before, $this->snapshot());
        $this->assertSame([], $this->backlogMessages());
        $this->assertSame(3, $report['cohort_a_eligible']);
        $this->assertSame(1, $report['cohort_a_no_engagement_sequences']);
        $this->assertSame(2, $report['cohort_b_eligible']);
        $this->assertSame(1, $report['cohort_b_due_now']);
        $this->assertSame(5, $report['total_eligible']);
        $this->assertSame(['already_engaged' => 3, 'prospect_bounced_unsubscribed_invalid' => 3, 'prospect_outcome_set' => 1, 'sequence_cancelled_bounce' => 1, 'suppressed' => 1], $report['excluded_a']);
        $this->assertSame(['suppressed' => 1], $report['excluded_b']);
        $this->assertStringContainsString('cohort_a raw=12 eligible=3', $output);
        $this->assertStringContainsString('cohort_b raw=3 eligible=2 due_now=1', $output);
        $this->assertStringContainsString('total_eligible=5', $output);
        $this->assertStringContainsString('dry_run=true', $output);
    }

    public function test_cohort_a_resends_exact_step_saves_message_id_and_reopens_no_engagement_sequence(): void
    {
        $email = $this->outageSent('2026-12-08 10:00:00', ['step' => 1], ['status' => ProspectStatus::NoEngagement], [
            'cancelled_at' => '2026-12-13 10:00:00',
            'completed_at' => '2026-12-13 10:00:00',
            'cancel_reason' => 'no_engagement',
        ]);

        $report = $this->runBatch();

        $this->assertSame(1, $report['sent']);
        $messages = $this->backlogMessages();
        $this->assertCount(1, $messages);
        $message = $messages[0]->getOriginalMessage();
        $this->assertSame('soporte@jramirezcr.com', $message->getFrom()[0]->getAddress());
        $this->assertSame($email->prospect->email, $message->getTo()[0]->getAddress());
        $this->assertSame('Asunto exacto', $message->getSubject());

        $email->refresh();
        $this->assertSame(ProspectEmailStatus::Sent, $email->status);
        $this->assertSame('2026-12-14 10:00:00', $email->sent_at->toDateTimeString());
        $this->assertNotNull($email->reprocessed_at);
        $this->assertSame('brevo_backlog', $email->reprocess_mailer);
        $this->assertSame($messages[0]->getMessageId(), $email->provider_message_id);
        $this->assertNotEmpty($email->provider_message_id);

        $sequence = $email->sequence->fresh();
        $this->assertNull($sequence->cancelled_at);
        $this->assertNull($sequence->cancel_reason);
        $this->assertNull($sequence->completed_at);
        $this->assertSame(ProspectStatus::InSequence, $email->prospect->fresh()->status);

        // Idempotent: a second run never re-sends the same row.
        $second = $this->runBatch();
        $this->assertSame(0, $second['sent']);
        $this->assertCount(1, $this->backlogMessages());
    }

    public function test_cohort_b_sends_due_pending_like_normal_sending(): void
    {
        $due = $this->pendingRow('2026-12-14 09:00:00', ['step' => 2]);
        $future = $this->pendingRow('2026-12-22 09:00:00', ['step' => 3]);

        $report = $this->runBatch();

        $this->assertSame(1, $report['sent']);
        $due->refresh();
        $this->assertSame(ProspectEmailStatus::Sent, $due->status);
        $this->assertSame('2026-12-14 10:00:00', $due->sent_at->toDateTimeString());
        $this->assertSame(1, $due->send_attempts);
        $this->assertNotEmpty($due->provider_message_id);
        $this->assertSame('Asunto 2', $due->rendered_subject);
        $this->assertSame(2, (int) $due->sequence->fresh()->current_step);
        $this->assertSame(1, (int) DailyEmailStat::query()->whereDate('date', today())->value('sent_count'));
        $this->assertSame(ProspectEmailStatus::Pending, $future->fresh()->status);
        $this->assertNull($future->fresh()->reprocessed_at);
    }

    public function test_daily_cap_holds_across_runs_and_resumes_next_day(): void
    {
        config(['prospecting.outage_reprocess.daily_limit' => 7, 'prospecting.outage_reprocess.batch_size' => 5]);

        for ($i = 0; $i < 6; $i++) {
            $this->outageSent('2026-12-09 10:0'.$i.':00');
            $this->pendingRow('2026-12-14 09:0'.$i.':00');
        }

        $this->assertSame(5, $this->runBatch()['sent']);
        $this->assertSame(2, $this->runBatch()['sent']);
        $third = $this->runBatch();
        $this->assertSame(0, $third['sent']);
        $this->assertSame('daily_cap_reached', $third['status']);
        $this->assertSame(7, ProspectEmail::query()->whereNotNull('reprocessed_at')->count());
        $this->assertCount(7, $this->backlogMessages());

        // Cohort A goes first (oldest outage sends).
        $this->assertSame(6, ProspectEmail::query()->whereNotNull('reprocessed_at')->where('step', 1)->where('scheduled_at', '<', '2026-12-13')->count());

        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00'));
        $this->assertSame(5, $this->runBatch()['sent']);
        $this->assertSame(0, $this->runBatch()['sent']);
        $this->assertSame(12, ProspectEmail::query()->whereNotNull('reprocessed_at')->count());
    }

    public function test_outside_send_window_sends_nothing(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-13 10:00:00')); // Sunday
        $this->outageSent();

        $this->assertSame('outside_window', $this->runBatch()['status']);
        $this->assertSame([], $this->backlogMessages());
    }

    public function test_bounce_rate_circuit_breaker_stops_sending(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->outageSent('2026-12-09 10:00:00', ['reprocessed_at' => now()->subDay(), 'provider_message_id' => "breaker{$i}@jramirezcr.com"], $i === 0 ? ['bounce_count' => 1, 'status' => ProspectStatus::Bounced] : []);
        }
        // The breaker only counts definitive bounces recorded as hard_bounce:<message-id>.
        ProcessedWebhookEvent::query()->create(['event_key' => 'hard_bounce:<breaker0@jramirezcr.com>']);
        $this->outageSent();

        $report = $this->runBatch();

        $this->assertSame('circuit_open', $report['status']);
        $this->assertSame('bounce_rate', $report['circuit']['reason']);
        $this->assertSame([], $this->backlogMessages());
    }

    public function test_spam_rate_circuit_breaker_stops_sending(): void
    {
        $complained = $this->outageSent('2026-12-09 10:00:00', ['reprocessed_at' => now()->subDay()]);
        SuppressionListEntry::query()->create(['email' => $complained->prospect->email, 'reason' => 'complaint', 'suppressed_at' => now()]);
        $this->outageSent();

        $report = $this->runBatch();

        $this->assertSame('circuit_open', $report['status']);
        $this->assertSame('spam_rate', $report['circuit']['reason']);
        $this->assertSame([], $this->backlogMessages());
    }

    public function test_send_failure_stops_the_batch_and_keeps_the_row_for_a_later_retry(): void
    {
        config(['mail.mailers.brevo_backlog' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 1]]);
        $first = $this->outageSent('2026-12-09 10:00:00');
        $second = $this->outageSent('2026-12-09 11:00:00');

        $report = $this->runBatch();

        $this->assertSame(0, $report['sent']);
        $this->assertSame(1, $report['failed']);
        $first->refresh();
        $this->assertSame(ProspectEmailStatus::Sent, $first->status);
        $this->assertNull($first->reprocessed_at);
        $this->assertSame('Outage reprocess send failed', $first->error_message);
        $this->assertNull($second->fresh()->last_attempt_at);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function stoppingOutcomes(): array
    {
        return [
            'not_interested' => ['not_interested'],
            'meeting_held' => ['meeting_held'],
            'hired' => ['hired'],
        ];
    }

    #[DataProvider('stoppingOutcomes')]
    public function test_send_action_skips_a_prospect_whose_outcome_stops_emails_right_before_sending(string $outcome): void
    {
        $email = $this->pendingRow();
        // The prospect was selected as eligible, then marked after selection and before the send.
        $email->prospect->update(['outcome' => $outcome]);
        $before = $this->snapshot();

        $sent = app(SendOutageReprocessEmailAction::class)->execute($email);

        $this->assertFalse($sent);
        $this->assertSame([], $this->backlogMessages());
        $this->assertSame($before, $this->snapshot());
    }

    public function test_send_action_still_sends_when_the_outcome_does_not_stop_emails(): void
    {
        $email = $this->pendingRow();

        $sent = app(SendOutageReprocessEmailAction::class)->execute($email);

        $this->assertTrue($sent);
        $this->assertCount(1, $this->backlogMessages());
    }

    public function test_batch_never_sends_to_a_not_interested_prospect_even_if_marked_after_selection(): void
    {
        $this->pendingRow('2026-12-14 09:00:00');
        $blocked = $this->pendingRow('2026-12-14 09:00:00', [], ['outcome' => 'not_interested']);

        $report = $this->runBatch();

        $this->assertSame(1, $report['sent']);
        $this->assertCount(1, $this->backlogMessages());
        $this->assertNull($blocked->fresh()->reprocessed_at);
    }
}
