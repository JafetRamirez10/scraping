<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Prospecting\SetProspectOutcomeAction;
use App\Enums\ProspectEmailStatus;
use App\Enums\ProspectOutcome;
use App\Enums\ProspectStatus;
use App\Models\Category;
use App\Models\EmailTemplate;
use App\Models\Prospect;
use App\Models\ProspectEmail;
use App\Models\ProspectSequence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SetProspectOutcomeTest extends TestCase
{
    use RefreshDatabase;

    public function test_hired_outcome_stops_pending_emails(): void
    {
        $prospect = $this->prospectWithPendingEmail();

        app(SetProspectOutcomeAction::class)->execute($prospect, ProspectOutcome::Hired);

        $prospect->refresh();

        $this->assertSame(ProspectOutcome::Hired, $prospect->outcome);
        $this->assertFalse($prospect->isContactable());
        $this->assertSame(
            ProspectEmailStatus::Skipped,
            $prospect->emails()->first()->status,
        );
        $this->assertNotNull($prospect->sequence->fresh()->cancelled_at);
    }

    public function test_reply_and_meeting_requested_outcomes_stop_pending_emails(): void
    {
        foreach ([ProspectOutcome::Replied, ProspectOutcome::MeetingRequested] as $index => $outcome) {
            $prospect = $this->prospectWithPendingEmail('lead-'.$index.'@example.org');

            app(SetProspectOutcomeAction::class)->execute($prospect, $outcome);

            $prospect->refresh();

            $this->assertSame($outcome, $prospect->outcome);
            $this->assertFalse($prospect->isContactable());
            $this->assertTrue($prospect->stopsFollowUpEmails());
            $this->assertSame(
                ProspectEmailStatus::Skipped,
                $prospect->emails()->first()->status,
            );
            $this->assertNotNull($prospect->sequence->fresh()->cancelled_at);
        }
    }

    private function prospectWithPendingEmail(string $email = 'lead@example.org'): Prospect
    {
        $category = Category::query()->firstOrCreate(
            ['slug' => 'logistica-outcome'],
            ['name' => 'Logística', 'search_query' => 'logistica'],
        );
        $template = EmailTemplate::query()->firstOrCreate(
            ['step' => 1],
            ['name' => 'Paso 1', 'subject' => 'Hola', 'body_html' => '<p>Hola</p>', 'is_active' => true],
        );
        $prospect = Prospect::query()->create([
            'category_id' => $category->id,
            'email' => $email,
            'status' => ProspectStatus::InSequence,
        ]);
        $sequence = ProspectSequence::query()->create([
            'prospect_id' => $prospect->id,
            'started_at' => now(),
        ]);
        ProspectEmail::query()->create([
            'prospect_id' => $prospect->id,
            'prospect_sequence_id' => $sequence->id,
            'email_template_id' => $template->id,
            'step' => 1,
            'scheduled_at' => now()->addDay(),
            'status' => ProspectEmailStatus::Pending,
        ]);

        return $prospect->fresh(['emails', 'sequence']);
    }
}
