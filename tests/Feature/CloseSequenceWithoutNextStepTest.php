<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Prospecting\HandleBrevoWebhookAction;
use App\Actions\Prospecting\HandleMailRushWebhookAction;
use App\Actions\Prospecting\ScheduleNextEmailAction;
use App\Enums\ProspectEmailStatus;
use App\Enums\ProspectOutcome;
use App\Enums\ProspectStatus;
use App\Enums\SequenceCancelReason;
use App\Models\Category;
use App\Models\EmailTemplate;
use App\Models\Prospect;
use App\Models\ProspectEmail;
use App\Models\ProspectSequence;
use App\Models\SuppressionListEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class CloseSequenceWithoutNextStepTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    private int $counter = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->category = Category::query()->create([
            'name' => 'Logística',
            'slug' => 'logistica-cierre',
            'search_query' => 'logistica',
        ]);
    }

    public function test_sequence_closes_with_no_next_step_when_the_next_template_is_missing(): void
    {
        $this->template(1, true);
        $this->template(2, true);
        $stepTwo = $this->sentOpenedStepTwo();

        app(ScheduleNextEmailAction::class)->afterEngagement($stepTwo);

        $sequence = $stepTwo->sequence->fresh();

        $this->assertFalse($sequence->isActive());
        $this->assertNotNull($sequence->completed_at);
        $this->assertNotNull($sequence->cancelled_at);
        $this->assertSame(SequenceCancelReason::NoNextStep, $sequence->cancel_reason);
        $this->assertSame('Sin paso siguiente', $sequence->cancel_reason->getLabel());
        $this->assertFalse($stepTwo->sequence->emails()->where('step', 3)->exists());
        $this->assertSame(ProspectStatus::SequenceCompleted, $stepTwo->prospect->fresh()->status);
        $this->assertTrue(EmailTemplate::query()->where('step', 2)->where('is_active', true)->exists());
    }

    public function test_sequence_closes_with_no_next_step_when_the_next_template_is_inactive(): void
    {
        $this->template(1, true);
        $this->template(2, true);
        $this->template(3, false);
        $stepTwo = $this->sentOpenedStepTwo();

        app(ScheduleNextEmailAction::class)->afterEngagement($stepTwo);

        $sequence = $stepTwo->sequence->fresh();

        $this->assertFalse($sequence->isActive());
        $this->assertSame(SequenceCancelReason::NoNextStep, $sequence->cancel_reason);
        $this->assertFalse(EmailTemplate::query()->where('step', 3)->where('is_active', true)->exists());
        $this->assertFalse($stepTwo->sequence->emails()->where('step', 3)->exists());
    }

    public function test_sequence_stays_active_and_schedules_when_the_next_template_is_active(): void
    {
        $this->template(1, true);
        $this->template(2, true);
        $this->template(3, true);
        $stepTwo = $this->sentOpenedStepTwo();

        app(ScheduleNextEmailAction::class)->afterEngagement($stepTwo);

        $sequence = $stepTwo->sequence->fresh();
        $stepThree = $sequence->emails()->where('step', 3)->first();

        $this->assertTrue($sequence->isActive());
        $this->assertNull($sequence->cancel_reason);
        $this->assertNotNull($stepThree);
        $this->assertSame(ProspectEmailStatus::Pending, $stepThree->status);
        $this->assertSame(ProspectStatus::InSequence, $stepTwo->prospect->fresh()->status);
    }

    public function test_opening_step_one_closes_when_step_two_template_is_inactive(): void
    {
        $this->template(1, true);
        $this->template(2, false);
        $this->template(3, true);
        $stepOne = $this->sentStepOne();
        $stepOne->update(['opened_at' => now()]);

        app(ScheduleNextEmailAction::class)->afterOpen($stepOne->fresh());

        $sequence = $stepOne->sequence->fresh();

        $this->assertFalse($sequence->isActive());
        $this->assertSame(SequenceCancelReason::NoNextStep, $sequence->cancel_reason);
        $this->assertFalse($sequence->emails()->where('step', 2)->exists());
    }

    public function test_reply_bounce_and_unsubscribe_keep_their_own_reasons(): void
    {
        $this->template(1, true);
        $this->template(2, true);
        $this->template(3, false);

        $reply = $this->sentOpenedStepTwo('reply@example.org');
        app(HandleMailRushWebhookAction::class)->execute([
            'event_type' => 'reply',
            'data' => [
                'original_recipient' => 'reply@example.org',
                'related_outgoing_message_id' => $reply->provider_message_id,
            ],
        ]);

        $bounce = $this->sentOpenedStepTwo('bounce@example.org');
        app(HandleBrevoWebhookAction::class)->execute('hard_bounce', [
            'email' => 'bounce@example.org',
        ]);

        $unsubscribe = $this->sentOpenedStepTwo('baja@example.org');
        $this->get(URL::signedRoute('unsubscribe', ['prospect' => $unsubscribe->prospect_id]))
            ->assertOk();

        $this->assertSame(SequenceCancelReason::Reply, $reply->sequence->fresh()->cancel_reason);
        $this->assertSame(SequenceCancelReason::Bounce, $bounce->sequence->fresh()->cancel_reason);
        $this->assertSame(SequenceCancelReason::Unsubscribe, $unsubscribe->sequence->fresh()->cancel_reason);
        $this->assertTrue(SuppressionListEntry::query()->where('email', 'bounce@example.org')->exists());
        $this->assertTrue(SuppressionListEntry::query()->where('email', 'baja@example.org')->exists());
        $this->assertSame(ProspectStatus::Bounced, $bounce->prospect->fresh()->status);
        $this->assertSame(ProspectStatus::Unsubscribed, $unsubscribe->prospect->fresh()->status);
        $this->assertNotSame(SequenceCancelReason::NoNextStep, $reply->sequence->fresh()->cancel_reason);
    }

    public function test_backfill_dry_run_changes_nothing_and_real_run_closes_only_stuck_sequences(): void
    {
        $this->template(1, true);
        $this->template(2, true);
        $this->template(3, false);

        $stuck = $this->sentOpenedStepTwo('stuck@example.org');
        $waiting = $this->sentUnopenedStepTwo('waiting@example.org');
        $replied = $this->sentOpenedStepTwo('replied@example.org');
        $replied->prospect->update(['outcome' => ProspectOutcome::Replied]);
        $scheduled = $this->sentOpenedStepTwo('scheduled@example.org');
        $this->pendingStepThree($scheduled);
        $skipped = $this->skippedStepOne('skipped@example.org');
        $alreadyClosed = $this->sentOpenedStepTwo('closed@example.org');
        $alreadyClosed->sequence->update([
            'cancelled_at' => now(),
            'completed_at' => now(),
            'cancel_reason' => SequenceCancelReason::Bounce,
        ]);

        $emailCount = ProspectEmail::query()->count();
        $sequenceCount = ProspectSequence::query()->count();
        $before = $this->sequenceSnapshot();

        $this->artisan('prospecting:close-no-next-step', ['--dry-run' => true])
            ->expectsOutputToContain('dry_run=true')
            ->expectsOutputToContain('closed=0')
            ->expectsOutputToContain('close_no_next_step=1')
            ->expectsOutputToContain('close_reply=1')
            ->expectsOutputToContain('skip_engagement_window=1')
            ->expectsOutputToContain('skip_domain_daily_limit=1')
            ->expectsOutputToContain('inside_engagement_window=1')
            ->expectsOutputToContain('outcome_replied=1')
            ->expectsOutputToContain('domain_daily_limit=1')
            ->expectsOutputToContain('next_step_unavailable=2')
            ->assertSuccessful();

        $this->assertSame($before, $this->sequenceSnapshot());
        $this->assertSame($emailCount, ProspectEmail::query()->count());
        $this->assertSame($sequenceCount, ProspectSequence::query()->count());
        $this->assertTrue($stuck->sequence->fresh()->isActive());

        $this->artisan('prospecting:close-no-next-step')
            ->expectsOutputToContain('dry_run=false')
            ->assertSuccessful();

        $this->assertSame(SequenceCancelReason::NoNextStep, $stuck->sequence->fresh()->cancel_reason);
        $this->assertFalse($stuck->sequence->fresh()->isActive());
        $this->assertSame(SequenceCancelReason::Reply, $replied->sequence->fresh()->cancel_reason);
        $this->assertTrue($waiting->sequence->fresh()->isActive());
        $this->assertTrue($scheduled->sequence->fresh()->isActive());
        $this->assertTrue($skipped->sequence->fresh()->isActive());
        $this->assertSame(SequenceCancelReason::Bounce, $alreadyClosed->sequence->fresh()->cancel_reason);
        $this->assertSame($emailCount, ProspectEmail::query()->count());
        $this->assertSame($sequenceCount, ProspectSequence::query()->count());

        $this->artisan('prospecting:close-no-next-step')
            ->expectsOutputToContain('closed=0')
            ->assertSuccessful();
    }

    public function test_backfill_applies_the_approved_group_rules(): void
    {
        $this->template(1, true);
        $this->template(2, true);
        $templateThree = $this->template(3, false);

        $lastStep = $this->sentLastStep('last@example.org');
        $unavailable = $this->sentOpenedStepTwo('unavailable@example.org');
        $advancedSkip = $this->sentOpenedStepTwo('advanced-skip@example.org');
        ProspectEmail::query()->create([
            'prospect_id' => $advancedSkip->prospect_id,
            'prospect_sequence_id' => $advancedSkip->prospect_sequence_id,
            'email_template_id' => $templateThree->id,
            'step' => 3,
            'scheduled_at' => now()->subDay(),
            'status' => ProspectEmailStatus::Skipped,
            'error_message' => 'step_disabled',
        ]);
        $replied = $this->sentOpenedStepTwo('reply-outcome@example.org');
        $replied->prospect->update(['outcome' => ProspectOutcome::Replied]);
        $waiting = $this->sentUnopenedStepTwo('window@example.org');
        $rejected = $this->rejectedStepOne('550@example.org', 'SMTP verify 550 mailbox unavailable', ProspectStatus::InSequence);
        $invalid = $this->rejectedStepOne('invalid@example.org', 'mailbox rejected', ProspectStatus::Invalid);
        SuppressionListEntry::query()->create([
            'email' => 'invalid@example.org',
            'reason' => 'manual',
            'suppressed_at' => now()->subDay(),
        ]);
        $domainLimit = $this->skippedStepOne('limit@example.org');

        $emailCount = ProspectEmail::query()->count();
        $sequenceCount = ProspectSequence::query()->count();
        $suppressionCount = SuppressionListEntry::query()->count();

        $this->artisan('prospecting:close-no-next-step', ['--dry-run' => true])
            ->expectsOutputToContain('close_no_next_step=3')
            ->expectsOutputToContain('close_reply=1')
            ->expectsOutputToContain('skip_engagement_window=1')
            ->expectsOutputToContain('close_bounce_invalid=2')
            ->expectsOutputToContain('skip_domain_daily_limit=1')
            ->expectsOutputToContain('closed=0')
            ->assertSuccessful();

        $this->assertTrue($lastStep->sequence->fresh()->isActive());
        $this->assertSame($emailCount, ProspectEmail::query()->count());
        $this->assertSame($sequenceCount, ProspectSequence::query()->count());
        $this->assertSame($suppressionCount, SuppressionListEntry::query()->count());

        $this->artisan('prospecting:close-no-next-step')->assertSuccessful();

        $this->assertSame(SequenceCancelReason::NoNextStep, $lastStep->sequence->fresh()->cancel_reason);
        $this->assertSame(SequenceCancelReason::NoNextStep, $unavailable->sequence->fresh()->cancel_reason);
        $this->assertSame(SequenceCancelReason::NoNextStep, $advancedSkip->sequence->fresh()->cancel_reason);
        $this->assertSame(SequenceCancelReason::Reply, $replied->sequence->fresh()->cancel_reason);
        $this->assertTrue($waiting->sequence->fresh()->isActive());
        $this->assertNull($waiting->sequence->fresh()->cancel_reason);
        $this->assertSame(SequenceCancelReason::Bounce, $rejected->sequence->fresh()->cancel_reason);
        $this->assertSame(ProspectStatus::Invalid, $rejected->prospect->fresh()->status);
        $this->assertTrue(SuppressionListEntry::query()->where('email', '550@example.org')->where('reason', 'bounce')->exists());
        $this->assertSame(SequenceCancelReason::Bounce, $invalid->sequence->fresh()->cancel_reason);
        $this->assertSame(ProspectStatus::Invalid, $invalid->prospect->fresh()->status);
        $this->assertSame(1, SuppressionListEntry::query()->where('email', 'invalid@example.org')->count());
        $this->assertSame('manual', SuppressionListEntry::query()->where('email', 'invalid@example.org')->first()->reason->value);
        $this->assertTrue($domainLimit->sequence->fresh()->isActive());
        $this->assertNull($domainLimit->sequence->fresh()->cancel_reason);
        $this->assertSame($emailCount, ProspectEmail::query()->count());
        $this->assertSame($sequenceCount, ProspectSequence::query()->count());

        $this->artisan('prospecting:close-no-next-step')
            ->expectsOutputToContain('closed=0')
            ->assertSuccessful();

        $this->assertSame(SequenceCancelReason::Reply, $replied->sequence->fresh()->cancel_reason);
        $this->assertSame($emailCount, ProspectEmail::query()->count());
        $this->assertSame($sequenceCount, ProspectSequence::query()->count());
    }

    private function template(int $step, bool $active): EmailTemplate
    {
        return EmailTemplate::query()->create([
            'name' => 'Paso '.$step,
            'step' => $step,
            'subject' => 'Hola',
            'body_html' => '<p>Hola</p>',
            'body_text' => 'Hola',
            'is_active' => $active,
        ]);
    }

    private function sentOpenedStepTwo(string $email = 'lead@example.org'): ProspectEmail
    {
        $prospect = $this->prospect($email);
        $sequence = $this->sequence($prospect, 2);
        $this->email($prospect, $sequence, 1, ProspectEmailStatus::Sent, now()->subDays(10), now()->subDays(9));

        return $this->email($prospect, $sequence, 2, ProspectEmailStatus::Sent, now()->subDays(3), now()->subDays(2));
    }

    private function sentUnopenedStepTwo(string $email): ProspectEmail
    {
        $prospect = $this->prospect($email);
        $sequence = $this->sequence($prospect, 2);
        $this->email($prospect, $sequence, 1, ProspectEmailStatus::Sent, now()->subDays(10), now()->subDays(9));

        return $this->email($prospect, $sequence, 2, ProspectEmailStatus::Sent, now()->subDays(2), null);
    }

    private function sentStepOne(): ProspectEmail
    {
        $prospect = $this->prospect('open1@example.org');
        $sequence = $this->sequence($prospect, 1);

        return $this->email($prospect, $sequence, 1, ProspectEmailStatus::Sent, now()->subDay(), null);
    }

    private function skippedStepOne(string $email): ProspectEmail
    {
        return $this->rejectedStepOne($email, 'Domain daily limit reached', ProspectStatus::InSequence);
    }

    private function rejectedStepOne(string $email, string $error, ProspectStatus $status): ProspectEmail
    {
        $prospect = $this->prospect($email);
        $prospect->update(['status' => $status]);
        $sequence = $this->sequence($prospect, 1);
        $row = $this->email($prospect, $sequence, 1, ProspectEmailStatus::Skipped, null, null);
        $row->update(['error_message' => $error]);

        return $row->fresh(['prospect', 'sequence']);
    }

    private function sentLastStep(string $email): ProspectEmail
    {
        $prospect = $this->prospect($email);
        $sequence = $this->sequence($prospect, 3);
        $this->email($prospect, $sequence, 1, ProspectEmailStatus::Sent, now()->subDays(20), now()->subDays(19));
        $this->email($prospect, $sequence, 2, ProspectEmailStatus::Sent, now()->subDays(10), now()->subDays(9));

        return $this->email($prospect, $sequence, 3, ProspectEmailStatus::Sent, now()->subDay(), null);
    }

    private function pendingStepThree(ProspectEmail $stepTwo): void
    {
        $template = EmailTemplate::query()->where('step', 3)->first()
            ?? $this->template(3, false);

        ProspectEmail::query()->create([
            'prospect_id' => $stepTwo->prospect_id,
            'prospect_sequence_id' => $stepTwo->prospect_sequence_id,
            'email_template_id' => $template->id,
            'step' => 3,
            'scheduled_at' => now()->addDays(10),
            'status' => ProspectEmailStatus::Pending,
        ]);
    }

    private function prospect(string $email): Prospect
    {
        $this->counter++;

        return Prospect::query()->create([
            'category_id' => $this->category->id,
            'company_name' => 'Empresa '.$this->counter,
            'email' => $email,
            'email_quality' => 'high',
            'status' => ProspectStatus::InSequence,
        ]);
    }

    private function sequence(Prospect $prospect, int $step): ProspectSequence
    {
        return ProspectSequence::query()->create([
            'prospect_id' => $prospect->id,
            'current_step' => $step,
            'started_at' => now()->subDays(12),
        ]);
    }

    private function email(
        Prospect $prospect,
        ProspectSequence $sequence,
        int $step,
        ProspectEmailStatus $status,
        mixed $sentAt,
        mixed $openedAt,
    ): ProspectEmail {
        $template = EmailTemplate::query()->where('step', $step)->firstOrFail();

        return ProspectEmail::query()->create([
            'prospect_id' => $prospect->id,
            'prospect_sequence_id' => $sequence->id,
            'email_template_id' => $template->id,
            'step' => $step,
            'scheduled_at' => now()->subDays(12),
            'sent_at' => $sentAt,
            'opened_at' => $openedAt,
            'status' => $status,
            'provider_message_id' => 'msg-'.$prospect->id.'-'.$step.'@example.org',
        ])->fresh(['prospect', 'sequence']);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function sequenceSnapshot(): array
    {
        return ProspectSequence::query()
            ->orderBy('id')
            ->get(['id', 'current_step', 'completed_at', 'cancelled_at', 'cancel_reason'])
            ->map(fn (ProspectSequence $sequence): array => $sequence->getAttributes())
            ->all();
    }
}
