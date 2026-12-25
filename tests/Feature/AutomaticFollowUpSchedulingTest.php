<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Prospecting\CheckEngagementTimeoutsAction;
use App\Actions\Prospecting\HandleBrevoWebhookAction;
use App\Actions\Prospecting\ScheduleNextEmailAction;
use App\Actions\Prospecting\SendProspectEmailAction;
use App\Enums\EmailQuality;
use App\Enums\ProspectEmailStatus;
use App\Enums\ProspectOutcome;
use App\Enums\ProspectStatus;
use App\Enums\SequenceCancelReason;
use App\Enums\SuppressionReason;
use App\Models\Category;
use App\Models\EmailTemplate;
use App\Models\Prospect;
use App\Models\ProspectEmail;
use App\Models\ProspectSequence;
use App\Models\SuppressionListEntry;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AutomaticFollowUpSchedulingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config([
            'mail.provider' => 'brevo',
            'prospecting.email.send_window_start' => '09:00',
            'prospecting.email.send_window_end' => '18:00',
            'prospecting.email.send_days' => ['mon', 'tue', 'wed', 'thu', 'fri'],
            'prospecting.sequence.step2_schedule_business_days_after_step1' => 4,
            'prospecting.sequence.step3_schedule_days_after_step2' => 7,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_sending_step_one_schedules_step_two_four_business_days_later_without_open(): void
    {
        // Monday 2026-12-28 10:30 -> +4 business days = Friday 2027-01-01 10:30
        Carbon::setTestNow(Carbon::parse('2026-12-28 10:30:00'));

        [$prospect, $sequence, $stepOne] = $this->createProspectWithStep(step: 1);

        $sent = app(SendProspectEmailAction::class)->execute($stepOne);

        $this->assertTrue($sent);
        $this->assertNull($stepOne->fresh()->opened_at);

        $stepTwo = ProspectEmail::query()
            ->where('prospect_sequence_id', $sequence->id)
            ->where('step', 2)
            ->first();

        $this->assertNotNull($stepTwo);
        $this->assertSame(ProspectEmailStatus::Pending, $stepTwo->status);
        $this->assertSame('2027-01-01 10:30:00', $stepTwo->scheduled_at->format('Y-m-d H:i:s'));
    }

    public function test_sending_step_one_skips_weekend_when_counting_four_business_days(): void
    {
        // Thursday 2026-12-31 14:00 -> Fri(1), Sat(skip), Sun(skip), Mon(2), Tue(3), Wed 2027-01-06(4) 14:00
        Carbon::setTestNow(Carbon::parse('2026-12-31 14:00:00'));

        [, $sequence, $stepOne] = $this->createProspectWithStep(step: 1);

        $this->assertTrue(app(SendProspectEmailAction::class)->execute($stepOne));

        $stepTwo = ProspectEmail::query()
            ->where('prospect_sequence_id', $sequence->id)
            ->where('step', 2)
            ->first();

        $this->assertNotNull($stepTwo);
        $this->assertSame('2027-01-06 14:00:00', $stepTwo->scheduled_at->format('Y-m-d H:i:s'));
    }

    public function test_sending_step_two_schedules_step_three_seven_days_later_without_open_or_click(): void
    {
        // Wednesday 2027-01-06 11:15 -> +7 days = Wednesday 2027-01-13 11:15
        Carbon::setTestNow(Carbon::parse('2027-01-06 11:15:00'));

        [, $sequence, $stepTwo] = $this->createProspectWithStep(step: 2);

        $this->assertTrue(app(SendProspectEmailAction::class)->execute($stepTwo));

        $stepThree = ProspectEmail::query()
            ->where('prospect_sequence_id', $sequence->id)
            ->where('step', 3)
            ->first();

        $this->assertNotNull($stepThree);
        $this->assertSame(ProspectEmailStatus::Pending, $stepThree->status);
        $this->assertSame('2027-01-13 11:15:00', $stepThree->scheduled_at->format('Y-m-d H:i:s'));
    }

    public function test_cutoffs_block_scheduling_and_sending(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-28 10:00:00'));

        $cases = [
            'replied_at' => function (Prospect $p, ProspectSequence $s, ProspectEmail $e): void {
                $e->update(['replied_at' => now()]);
            },
            'outcome_replied' => function (Prospect $p): void {
                $p->update(['outcome' => ProspectOutcome::Replied]);
            },
            'outcome_meeting_requested' => function (Prospect $p): void {
                $p->update(['outcome' => ProspectOutcome::MeetingRequested]);
            },
            'outcome_not_interested' => function (Prospect $p): void {
                $p->update(['outcome' => ProspectOutcome::NotInterested]);
            },
            'follow_up_stopped' => function (Prospect $p, ProspectSequence $s): void {
                $s->update([
                    'cancelled_at' => now(),
                    'cancel_reason' => SequenceCancelReason::FollowUpStopped,
                    'completed_at' => now(),
                ]);
            },
            'bounced' => function (Prospect $p): void {
                $p->update(['status' => ProspectStatus::Bounced]);
            },
            'unsubscribed' => function (Prospect $p): void {
                $p->update(['status' => ProspectStatus::Unsubscribed, 'unsubscribed_at' => now()]);
            },
            'suppressed' => function (Prospect $p): void {
                SuppressionListEntry::query()->create([
                    'email' => strtolower($p->email),
                    'reason' => SuppressionReason::Bounce,
                    'suppressed_at' => now(),
                ]);
            },
            'step2_disabled' => function (Prospect $p): void {
                $p->update(['disable_step_2' => true]);
            },
            'low_quality' => function (Prospect $p): void {
                $p->update(['email_quality' => EmailQuality::Low]);
            },
        ];

        $scheduler = app(ScheduleNextEmailAction::class);
        $sender = app(SendProspectEmailAction::class);

        foreach ($cases as $label => $mutate) {
            // 1) Cutoff blocks scheduling step 2 after step 1 is sent
            [$prospect, $sequence, $stepOne] = $this->createProspectWithStep(
                step: 1,
                email: 'sched-'.$label.'@example.org',
            );
            $stepOne->update(['status' => ProspectEmailStatus::Sent, 'sent_at' => now()]);
            $mutate($prospect, $sequence, $stepOne);

            $scheduled = $scheduler->afterSend($stepOne->fresh(['prospect', 'sequence']));

            $this->assertNull($scheduled, 'Expected no step 2 scheduled for cutoff: '.$label);
            $this->assertFalse(
                ProspectEmail::query()->where('prospect_sequence_id', $sequence->id)->where('step', 2)->exists(),
                'Step 2 row should not exist for cutoff: '.$label,
            );

            // 2) Cutoff also blocks sending an already-pending step 2
            [$prospect2, $sequence2, $stepTwo] = $this->createProspectWithStep(
                step: 2,
                email: 'send-'.$label.'@example.org',
            );
            $mutate($prospect2, $sequence2, $stepTwo);

            $this->assertFalse(
                $sender->execute($stepTwo->fresh()),
                'Expected step 2 send to be blocked for cutoff: '.$label,
            );
            $this->assertSame(
                ProspectEmailStatus::Skipped,
                $stepTwo->fresh()->status,
                'Expected step 2 to be marked Skipped for cutoff: '.$label,
            );
        }
    }

    public function test_open_and_click_webhooks_record_timestamps_without_duplicating_steps(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-28 10:00:00'));

        [$prospect, $sequence, $stepOne] = $this->createProspectWithStep(step: 1, email: 'webhook@example.org');

        $this->assertTrue(app(SendProspectEmailAction::class)->execute($stepOne));
        $this->assertSame(1, ProspectEmail::query()->where('prospect_sequence_id', $sequence->id)->where('step', 2)->count());

        $webhook = app(HandleBrevoWebhookAction::class);
        $webhook->execute('opened', ['email' => 'webhook@example.org']);
        $webhook->execute('unique_opened', ['email' => 'webhook@example.org']);
        $webhook->execute('click', ['email' => 'webhook@example.org']);

        $stepOne->refresh();
        $this->assertNotNull($stepOne->opened_at);
        $this->assertNotNull($stepOne->clicked_at);
        $this->assertSame(1, ProspectEmail::query()->where('prospect_sequence_id', $sequence->id)->where('step', 2)->count());
        $this->assertSame(0, ProspectEmail::query()->where('prospect_sequence_id', $sequence->id)->where('step', 3)->count());
    }

    public function test_engagement_timeout_action_does_not_close_unopened_sequences(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-28 10:00:00'));

        [$prospect, $sequence, $stepOne] = $this->createProspectWithStep(step: 1, email: 'unopened@example.org');
        $stepOne->update([
            'status' => ProspectEmailStatus::Sent,
            'sent_at' => now()->subDays(10),
            'opened_at' => null,
        ]);

        app(CheckEngagementTimeoutsAction::class)->execute();

        $this->assertNull($sequence->fresh()->cancelled_at);
        $this->assertSame(ProspectStatus::InSequence, $prospect->fresh()->status);
    }

    /**
     * @return array{0: Prospect, 1: ProspectSequence, 2: ProspectEmail}
     */
    private function createProspectWithStep(int $step, string $email = 'prospect@example.org'): array
    {
        $category = Category::query()->firstOrCreate(
            ['slug' => 'auto-followup-cat'],
            ['name' => 'Auto FollowUp', 'search_query' => 'auto'],
        );

        foreach ([1, 2, 3] as $s) {
            EmailTemplate::query()->firstOrCreate(
                ['step' => $s],
                [
                    'name' => 'Paso '.$s,
                    'subject' => 'Asunto '.$s,
                    'body_html' => '<p>Cuerpo '.$s.'</p>',
                    'is_active' => true,
                ],
            );
        }

        $prospect = Prospect::query()->create([
            'category_id' => $category->id,
            'company_name' => 'Empresa Demo',
            'email' => $email,
            'email_quality' => EmailQuality::High,
            'status' => ProspectStatus::InSequence,
        ]);

        $sequence = ProspectSequence::query()->create([
            'prospect_id' => $prospect->id,
            'started_at' => now(),
        ]);

        $template = EmailTemplate::query()->where('step', $step)->firstOrFail();

        $prospectEmail = ProspectEmail::query()->create([
            'prospect_id' => $prospect->id,
            'prospect_sequence_id' => $sequence->id,
            'email_template_id' => $template->id,
            'step' => $step,
            'scheduled_at' => now(),
            'status' => ProspectEmailStatus::Pending,
        ]);

        return [$prospect, $sequence, $prospectEmail];
    }
}
