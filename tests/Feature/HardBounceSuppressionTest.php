<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Prospecting\HandleBrevoWebhookAction;
use App\Actions\Prospecting\SelectBacklogProspectsAction;
use App\Actions\Prospecting\SelectOutageReprocessEmailsAction;
use App\Actions\Prospecting\SendBacklogEmailAction;
use App\Actions\Prospecting\SendOutageReprocessEmailAction;
use App\Actions\Prospecting\SendProspectEmailAction;
use App\Actions\Prospecting\StartProspectSequenceAction;
use App\DataTransferObjects\BacklogCandidate;
use App\Enums\ProspectEmailStatus;
use App\Enums\ProspectStatus;
use App\Enums\SequenceCancelReason;
use App\Models\Category;
use App\Models\EmailTemplate;
use App\Models\Prospect;
use App\Models\ProspectEmail;
use App\Models\ProspectSequence;
use App\Models\SuppressionListEntry;
use App\Services\Mail\OutboundMailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

class HardBounceSuppressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_smtp_550_suppresses_the_prospect_and_does_not_retry(): void
    {
        $this->mock(OutboundMailer::class, function ($mock): void {
            $mock->shouldReceive('send')->once()->andThrow(
                new RuntimeException('Expected response code "250" but got code "550", with message "550 5.1.1 User unknown"'),
            );
        });

        [$prospect, $pending, $later] = $this->pendingSequence('smtp550@example.org');

        $this->assertFalse(app(SendProspectEmailAction::class)->execute($pending));

        $this->assertSuppressedAsBounce($prospect, ProspectStatus::Bounced);
        $this->assertSame(ProspectEmailStatus::Skipped, $pending->fresh()->status);
        $this->assertSame(ProspectEmailStatus::Skipped, $later->fresh()->status);
        $this->assertSame(0, (int) $pending->fresh()->send_attempts);

        $this->assertFalse(app(SendProspectEmailAction::class)->execute($later->fresh()));
        $this->assertNull(app(StartProspectSequenceAction::class)->execute($prospect->fresh()));
    }

    public function test_smtp_551_and_553_are_treated_as_hard_bounces(): void
    {
        foreach (['551 User not local', '553 Mailbox name not allowed'] as $index => $message) {
            $this->mock(OutboundMailer::class, function ($mock) use ($message): void {
                $mock->shouldReceive('send')->once()->andThrow(new RuntimeException($message));
            });

            [$prospect, $pending] = $this->pendingSequence('smtp55'.$index.'@example.org');

            app(SendProspectEmailAction::class)->execute($pending);

            $this->assertSuppressedAsBounce($prospect, ProspectStatus::Bounced);
        }
    }

    public function test_brevo_invalid_event_marks_the_prospect_invalid_and_suppresses(): void
    {
        [$prospect, $pending] = $this->pendingSequence('invalid-event@example.org');
        $pending->update([
            'status' => ProspectEmailStatus::Sent,
            'sent_at' => now()->subHour(),
            'provider_message_id' => 'invalid-msg@example.org',
        ]);

        app(HandleBrevoWebhookAction::class)->execute('invalid', [
            'email' => $prospect->email,
        ]);

        $this->assertSuppressedAsBounce($prospect, ProspectStatus::Invalid);
        $this->assertSame(SequenceCancelReason::Bounce, $prospect->sequence->fresh()->cancel_reason);
    }

    public function test_brevo_hard_bounce_still_suppresses_as_bounced(): void
    {
        [$prospect] = $this->pendingSequence('hard@example.org');

        app(HandleBrevoWebhookAction::class)->execute('hard_bounce', [
            'email' => $prospect->email,
        ]);

        $this->assertSuppressedAsBounce($prospect, ProspectStatus::Bounced);
    }

    public function test_outage_reprocess_and_backlog_skip_a_suppressed_prospect_and_record_smtp_550(): void
    {
        config([
            'prospecting.outage_reprocess.mailer' => 'brevo_backlog',
            'prospecting.backlog_rescue.mailer' => 'brevo_backlog',
            'prospecting.backlog_rescue.from_address' => 'soporte@jramirezr.com',
        ]);

        [$outageProspect, $outageEmail] = $this->pendingSequence('outage550@example.org');
        $outageEmail->update([
            'status' => ProspectEmailStatus::Sent,
            'sent_at' => now()->subDays(2),
            'rendered_subject' => 'Hola',
            'rendered_body_html' => '<p>Hola</p>',
            'rendered_body_text' => 'Hola',
        ]);

        Mail::shouldReceive('mailer')->once()->andThrow(new RuntimeException('got code "550"'));

        $this->assertFalse(app(SendOutageReprocessEmailAction::class)->execute($outageEmail->fresh()));
        $this->assertSuppressedAsBounce($outageProspect, ProspectStatus::Bounced);
        $this->assertFalse(app(SendOutageReprocessEmailAction::class)->execute($outageEmail->fresh()));
        $this->assertSame(
            'suppressed',
            app(SelectOutageReprocessEmailsAction::class)->exclusionReason(
                $outageEmail->fresh(['prospect', 'sequence', 'template']),
                collect([strtolower($outageProspect->email) => 1]),
                true,
            ),
        );

        [$backlogProspect, $backlogEmail] = $this->closedNoEngagement('backlog550@example.org');
        Mail::shouldReceive('mailer')->once()->andThrow(new RuntimeException('550 Mailbox unavailable'));

        $candidate = new BacklogCandidate(
            sequenceId: $backlogEmail->prospect_sequence_id,
            prospectId: $backlogProspect->id,
            email: $backlogProspect->email,
            quality: 'high',
            step: 2,
            lastSentAt: now()->subDays(10),
            ageDays: 10,
            pendingEmailId: null,
        );

        $this->assertFalse(app(SendBacklogEmailAction::class)->execute($candidate));
        $this->assertSuppressedAsBounce($backlogProspect, ProspectStatus::Bounced);
        $this->assertFalse(app(SendBacklogEmailAction::class)->execute($candidate));
        $this->assertFalse(
            app(SelectBacklogProspectsAction::class)->execute()->contains(
                fn (BacklogCandidate $row): bool => $row->prospectId === $backlogProspect->id,
            ),
        );
    }

    /**
     * @return array{0: Prospect, 1: ProspectEmail, 2?: ProspectEmail}
     */
    private function pendingSequence(string $email): array
    {
        $category = Category::query()->firstOrCreate(
            ['slug' => 'logistica-bounce'],
            ['name' => 'Logística', 'search_query' => 'logistica'],
        );
        $templateOne = EmailTemplate::query()->firstOrCreate(
            ['step' => 1],
            ['name' => 'Paso 1', 'subject' => 'Hola', 'body_html' => '<p>Hola</p>', 'body_text' => 'Hola', 'is_active' => true],
        );
        $templateTwo = EmailTemplate::query()->firstOrCreate(
            ['step' => 2],
            ['name' => 'Paso 2', 'subject' => 'Hola', 'body_html' => '<p>Hola</p>', 'body_text' => 'Hola', 'is_active' => true],
        );
        $prospect = Prospect::query()->create([
            'category_id' => $category->id,
            'company_name' => 'Empresa',
            'email' => $email,
            'email_quality' => 'high',
            'status' => ProspectStatus::InSequence,
        ]);
        $sequence = ProspectSequence::query()->create([
            'prospect_id' => $prospect->id,
            'current_step' => 1,
            'started_at' => now(),
        ]);
        $pending = ProspectEmail::query()->create([
            'prospect_id' => $prospect->id,
            'prospect_sequence_id' => $sequence->id,
            'email_template_id' => $templateOne->id,
            'step' => 1,
            'scheduled_at' => now()->subMinute(),
            'status' => ProspectEmailStatus::Pending,
        ]);
        $later = ProspectEmail::query()->create([
            'prospect_id' => $prospect->id,
            'prospect_sequence_id' => $sequence->id,
            'email_template_id' => $templateTwo->id,
            'step' => 2,
            'scheduled_at' => now()->addDay(),
            'status' => ProspectEmailStatus::Pending,
        ]);

        return [$prospect->fresh(['sequence']), $pending, $later];
    }

    /**
     * @return array{0: Prospect, 1: ProspectEmail}
     */
    private function closedNoEngagement(string $email): array
    {
        [$prospect, $stepOne] = $this->pendingSequence($email);
        $stepOne->update([
            'status' => ProspectEmailStatus::Sent,
            'sent_at' => now()->subDays(10),
        ]);
        $prospect->update(['status' => ProspectStatus::NoEngagement]);
        $prospect->sequence->update([
            'cancelled_at' => now()->subDays(5),
            'completed_at' => now()->subDays(5),
            'cancel_reason' => SequenceCancelReason::NoEngagement,
        ]);
        EmailTemplate::query()->where('step', 2)->update(['is_active' => true]);

        return [$prospect->fresh(['sequence']), $stepOne->fresh()];
    }

    private function assertSuppressedAsBounce(Prospect $prospect, ProspectStatus $status): void
    {
        $prospect->refresh();

        $this->assertSame($status, $prospect->status);
        $this->assertFalse($prospect->isContactable());
        $this->assertTrue(
            SuppressionListEntry::query()
                ->where('email', strtolower($prospect->email))
                ->where('reason', 'bounce')
                ->exists(),
        );
        $this->assertSame(SequenceCancelReason::Bounce, $prospect->sequence()->first()->cancel_reason);
        $this->assertNotNull($prospect->sequence()->first()->cancelled_at);
        $this->assertNotNull($prospect->sequence()->first()->completed_at);
    }
}
