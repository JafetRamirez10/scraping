<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Prospecting\RunBacklogRescueBatchAction;
use App\Actions\Prospecting\SelectBacklogProspectsAction;
use App\Actions\Prospecting\SendBacklogEmailAction;
use App\DataTransferObjects\BacklogCandidate;
use App\Enums\ProspectEmailStatus;
use App\Enums\ProspectStatus;
use App\Mail\ProspectOutreachMail;
use App\Models\Category;
use App\Models\DailyEmailStat;
use App\Models\EmailTemplate;
use App\Models\Prospect;
use App\Models\ProspectEmail;
use App\Models\ProspectSequence;
use App\Models\SuppressionListEntry;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BacklogRescueTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    /** @var array<int, EmailTemplate> */
    private array $templates = [];

    private int $counter = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday inside the default 09:00-18:00 window.
        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00'));

        config([
            'prospecting.backlog_rescue.enabled' => true,
            'prospecting.backlog_rescue.mailer' => 'brevo_backlog',
            'prospecting.backlog_rescue.from_address' => 'soporte@jramirezr.com',
            'prospecting.backlog_rescue.from_name' => 'Soporte',
            'prospecting.backlog_rescue.daily_limit' => 25,
            'prospecting.backlog_rescue.batch_size' => 5,
            'prospecting.backlog_rescue.max_age_days' => 60,
            'prospecting.backlog_rescue.breaker_min_sample' => 20,
            'prospecting.backlog_rescue.bounce_rate_stop' => 0.03,
            'prospecting.backlog_rescue.spam_rate_stop' => 0.001,
            'prospecting.sequence.step3_schedule_days_after_step2' => 15,
        ]);

        $this->category = Category::query()->create(['name' => 'Logística', 'slug' => 'logistica-bl', 'search_query' => 'logistica']);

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
     * A sequence closed as no_engagement. $sent maps step => days ago it was sent.
     *
     * @param  array<int, int>  $sent
     * @param  array<string, mixed>  $prospectAttributes
     */
    private function closedSequence(array $sent = [1 => 10], array $prospectAttributes = []): ProspectSequence
    {
        $this->counter++;

        $prospect = Prospect::query()->create(array_merge([
            'category_id' => $this->category->id,
            'company_name' => 'Empresa '.$this->counter,
            'email' => "lead{$this->counter}@example.org",
            'email_quality' => 'high',
            'status' => ProspectStatus::NoEngagement,
        ], $prospectAttributes));

        $sequence = ProspectSequence::query()->create([
            'prospect_id' => $prospect->id,
            'current_step' => max(array_keys($sent) ?: [1]),
            'started_at' => now()->subDays(90),
        ]);

        foreach ($sent as $step => $daysAgo) {
            ProspectEmail::query()->create([
                'prospect_id' => $prospect->id,
                'prospect_sequence_id' => $sequence->id,
                'email_template_id' => $this->templates[$step]->id,
                'step' => $step,
                'scheduled_at' => now()->subDays($daysAgo),
                'sent_at' => now()->subDays($daysAgo),
                'status' => ProspectEmailStatus::Sent,
            ]);
        }

        // Closed by the no_engagement timeout 5 days after step 1; later sends are backlog sends.
        $cancelledAt = now()->subDays(max(0, ($sent[1] ?? 10) - 5));
        $sequence->update([
            'cancelled_at' => $cancelledAt,
            'completed_at' => $cancelledAt,
            'cancel_reason' => 'no_engagement',
        ]);

        return $sequence->fresh();
    }

    /**
     * @return array<int, int>
     */
    private function eligibleProspectIds(): array
    {
        return app(SelectBacklogProspectsAction::class)->execute()
            ->filter(fn ($c): bool => $c->ageDays <= 60)
            ->map(fn ($c): int => $c->prospectId)
            ->values()
            ->all();
    }

    public function test_eligibility_excludes_every_unsafe_case(): void
    {
        $good = $this->closedSequence();
        $low = $this->closedSequence([1 => 10], ['email_quality' => 'low']);
        $suppressed = $this->closedSequence();
        SuppressionListEntry::query()->create(['email' => $suppressed->prospect->email, 'reason' => 'unsubscribe', 'suppressed_at' => now()]);
        $outcome = $this->closedSequence([1 => 10], ['outcome' => 'replied']);
        $notInterested = $this->closedSequence([1 => 10], ['outcome' => 'not_interested']);
        $bounceCount = $this->closedSequence([1 => 10], ['bounce_count' => 1]);
        $unsubscribed = $this->closedSequence([1 => 10], ['unsubscribed_at' => now()->subDay()]);
        $statusBounced = $this->closedSequence([1 => 10], ['status' => ProspectStatus::Bounced]);
        $bouncedRow = $this->closedSequence();
        ProspectEmail::query()->where('prospect_sequence_id', $bouncedRow->id)->update(['status' => ProspectEmailStatus::Bounced->value]);
        $replied = $this->closedSequence();
        ProspectEmail::query()->where('prospect_sequence_id', $replied->id)->update(['replied_at' => now()->subDays(2)]);
        $disabled = $this->closedSequence([1 => 10], ['disable_step_2' => true]);
        $tooOld = $this->closedSequence([1 => 75]);
        $otherReason = $this->closedSequence();
        $otherReason->update(['cancel_reason' => 'bounce']);
        $allSent = $this->closedSequence([1 => 50, 2 => 40, 3 => 20]);

        $this->assertSame([$good->prospect_id], $this->eligibleProspectIds());
    }

    public function test_inactive_step3_template_and_step3_gap_are_respected(): void
    {
        $due = $this->closedSequence([1 => 40, 2 => 20]);
        $notYetDue = $this->closedSequence([1 => 20, 2 => 5]);

        $candidates = app(SelectBacklogProspectsAction::class)->execute();
        $this->assertSame([$due->prospect_id], $candidates->pluck('prospectId')->all());
        $this->assertSame(3, $candidates->first()->step);

        $this->templates[3]->update(['is_active' => false]);

        $this->assertSame([], $this->eligibleProspectIds());
    }

    public function test_priority_is_high_first_then_most_recent_then_step_two(): void
    {
        $mediumRecent = $this->closedSequence([1 => 5], ['email_quality' => 'medium']);
        $highOld = $this->closedSequence([1 => 45]);
        $highRecentStep3 = $this->closedSequence([1 => 40, 2 => 20]);
        $highRecent = $this->closedSequence([1 => 8]);

        $this->assertSame([
            $highRecent->prospect_id,
            $highRecentStep3->prospect_id,
            $highOld->prospect_id,
            $mediumRecent->prospect_id,
        ], $this->eligibleProspectIds());
    }

    public function test_residual_pending_row_is_reused_and_never_duplicated(): void
    {
        Mail::fake();
        $sequence = $this->closedSequence();
        $pending = ProspectEmail::query()->create([
            'prospect_id' => $sequence->prospect_id,
            'prospect_sequence_id' => $sequence->id,
            'email_template_id' => $this->templates[2]->id,
            'step' => 2,
            'scheduled_at' => now()->subDays(3),
            'status' => ProspectEmailStatus::Pending,
        ]);

        $candidate = app(SelectBacklogProspectsAction::class)->execute()->first();
        $this->assertSame($pending->id, $candidate->pendingEmailId);

        $first = app(RunBacklogRescueBatchAction::class)->execute();
        $second = app(RunBacklogRescueBatchAction::class)->execute();

        $this->assertSame(1, $first['sent']);
        $this->assertSame(0, $second['sent']);
        $this->assertSame(1, ProspectEmail::query()->where('prospect_sequence_id', $sequence->id)->where('step', 2)->count());
        $this->assertSame(ProspectEmailStatus::Sent, $pending->fresh()->status);
        Mail::assertSentCount(1);
    }

    public function test_paused_by_default_sends_nothing_and_dry_run_never_writes(): void
    {
        Mail::fake();
        $this->closedSequence();
        config(['prospecting.backlog_rescue.enabled' => false]);
        $rows = ProspectEmail::query()->count();

        $live = app(RunBacklogRescueBatchAction::class)->execute();
        $dry = app(RunBacklogRescueBatchAction::class)->execute(dryRun: true);

        $this->assertSame('disabled', $live['status']);
        $this->assertSame(0, $live['sent']);
        $this->assertSame(1, $dry['eligible']);
        $this->assertSame(0, $dry['sent']);
        $this->assertSame($rows, ProspectEmail::query()->count());
        Mail::assertNothingSent();

        $this->artisan('prospecting:backlog-rescue')->expectsOutputToContain('status=disabled')->assertSuccessful();
        Mail::assertNothingSent();
    }

    public function test_config_default_keeps_backlog_rescue_disabled(): void
    {
        $config = require base_path('config/prospecting.php');

        $this->assertFalse($config['backlog_rescue']['enabled']);
        $this->assertSame('brevo_backlog', $config['backlog_rescue']['mailer']);
        $this->assertSame('smtp', config('mail.mailers.brevo_backlog.transport'));
    }

    public function test_enabled_sends_through_brevo_backlog_from_soporte_within_daily_cap(): void
    {
        Mail::fake();
        config(['prospecting.backlog_rescue.daily_limit' => 2]);
        $this->closedSequence([1 => 6]);
        $this->closedSequence([1 => 7]);
        $this->closedSequence([1 => 8]);

        $report = app(RunBacklogRescueBatchAction::class)->execute();

        $this->assertSame(2, $report['sent']);
        Mail::assertSentCount(2);
        Mail::assertSent(ProspectOutreachMail::class, fn (ProspectOutreachMail $mail): bool => $mail->mailer === 'brevo_backlog'
            && collect($mail->from)->contains('address', 'soporte@jramirezr.com'));
        $this->assertSame(0, DailyEmailStat::query()->sum('sent_count'));
        $this->assertSame(0, app(RunBacklogRescueBatchAction::class)->execute()['sent']);
        $this->assertSame('no_engagement', ProspectSequence::query()->first()->cancel_reason->value);
    }

    public function test_bounce_rate_circuit_breaker_stops_sending(): void
    {
        Mail::fake();
        // 20 backlog sends in the window, one bounced afterwards: 5% > 3%.
        for ($i = 0; $i < 20; $i++) {
            $this->closedSequence([1 => 30, 2 => 1]);
        }
        Prospect::query()->first()->update(['bounce_count' => 1, 'status' => ProspectStatus::Bounced]);
        $this->closedSequence([1 => 6]);

        $report = app(RunBacklogRescueBatchAction::class)->execute();

        $this->assertSame('circuit_open', $report['status']);
        $this->assertSame('bounce_rate', $report['circuit']['reason']);
        Mail::assertNothingSent();
    }

    public function test_spam_rate_circuit_breaker_stops_sending(): void
    {
        Mail::fake();
        for ($i = 0; $i < 5; $i++) {
            $this->closedSequence([1 => 30, 2 => 1]);
        }
        SuppressionListEntry::query()->create(['email' => Prospect::query()->first()->email, 'reason' => 'complaint', 'suppressed_at' => now()]);
        $this->closedSequence([1 => 6]);

        $report = app(RunBacklogRescueBatchAction::class)->execute();

        $this->assertSame('circuit_open', $report['status']);
        $this->assertSame('spam_rate', $report['circuit']['reason']);
        Mail::assertNothingSent();
    }

    public function test_below_minimum_sample_a_single_bounce_does_not_trip(): void
    {
        Mail::fake();
        for ($i = 0; $i < 5; $i++) {
            $this->closedSequence([1 => 30, 2 => 1]);
        }
        Prospect::query()->first()->update(['bounce_count' => 1]);
        $this->closedSequence([1 => 6]);

        $report = app(RunBacklogRescueBatchAction::class)->execute();

        $this->assertFalse($report['circuit']['tripped']);
        $this->assertSame(1, $report['sent']);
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
        Mail::fake();
        $sequence = $this->closedSequence([1 => 10]);
        $candidate = new BacklogCandidate(
            sequenceId: $sequence->id,
            prospectId: $sequence->prospect_id,
            email: (string) $sequence->prospect->email,
            quality: 'high',
            step: 2,
            lastSentAt: now()->subDays(10),
            ageDays: 10,
            pendingEmailId: null,
        );
        // Selected as eligible, then marked after selection and before the send.
        $sequence->prospect->update(['outcome' => $outcome]);
        $emailsBefore = ProspectEmail::query()->count();

        $sent = app(SendBacklogEmailAction::class)->execute($candidate);

        $this->assertFalse($sent);
        Mail::assertNothingSent();
        $this->assertSame($emailsBefore, ProspectEmail::query()->count());
    }

    public function test_batch_never_sends_to_a_not_interested_prospect(): void
    {
        Mail::fake();
        $this->closedSequence([1 => 10]);
        $this->closedSequence([1 => 11], ['outcome' => 'not_interested']);

        $report = app(RunBacklogRescueBatchAction::class)->execute();

        $this->assertSame(1, $report['sent']);
        Mail::assertSentCount(1);
    }
}
