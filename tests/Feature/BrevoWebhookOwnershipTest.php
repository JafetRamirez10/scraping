<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ProspectEmailStatus;
use App\Enums\ProspectStatus;
use App\Jobs\ForwardBrevoWebhookJob;
use App\Models\Category;
use App\Models\EmailTemplate;
use App\Models\Prospect;
use App\Models\ProspectEmail;
use App\Models\ProspectSequence;
use App\Models\SuppressionListEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BrevoWebhookOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private int $counter = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.brevo.webhook_secret' => null,
            'app.url' => 'https://scan2.jramirez.cc',
            'services.brevo.forward_urls' => [],
        ]);
    }

    private function sentEmail(string $providerMessageId): ProspectEmail
    {
        $this->counter++;

        $category = Category::query()->firstOrCreate(['slug' => 'own'], ['name' => 'Own', 'search_query' => 'own']);
        $template = EmailTemplate::query()->firstOrCreate(['step' => 1, 'name' => 'Own'], [
            'subject' => 'Asunto',
            'body_html' => '<p>Hola</p>',
            'body_text' => 'Hola',
            'is_active' => true,
        ]);

        $p = Prospect::query()->create([
            'category_id' => $category->id,
            'company_name' => 'Empresa '.$this->counter,
            'email' => "own{$this->counter}@example.org",
            'email_quality' => 'high',
            'status' => ProspectStatus::InSequence,
        ]);

        $s = ProspectSequence::query()->create([
            'prospect_id' => $p->id,
            'current_step' => 1,
            'started_at' => now()->subDays(3),
        ]);

        return ProspectEmail::query()->create([
            'prospect_id' => $p->id,
            'prospect_sequence_id' => $s->id,
            'email_template_id' => $template->id,
            'step' => 1,
            'scheduled_at' => now()->subDay(),
            'sent_at' => now()->subDay(),
            'status' => ProspectEmailStatus::Sent,
            'provider_message_id' => $providerMessageId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        return [
            'pwe' => DB::table('processed_webhook_events')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'emails' => DB::table('prospect_emails')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'prospects' => DB::table('prospects')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'suppression' => DB::table('suppression_list')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'stats' => DB::table('daily_email_stats')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    public function test_event_for_a_message_sent_by_another_instance_is_ignored_without_writes(): void
    {
        $own = $this->sentEmail('mine1@jramirezcr.com');
        $before = $this->snapshot();

        foreach (['delivered', 'opened', 'hard_bounce', 'soft_bounce', 'blocked', 'unsubscribed'] as $event) {
            $this->postJson('/webhooks/brevo', [
                'event' => $event,
                'email' => $own->prospect->email,
                'message-id' => '<sibling-'.$event.'@jramirezcr.com>',
            ])->assertOk()->assertJson(['message' => 'Ignored: message not sent by this instance']);
        }

        $this->assertSame($before, $this->snapshot());
        $this->assertSame(0, DB::table('processed_webhook_events')->count());
    }

    public function test_event_without_message_id_is_ignored_without_writes(): void
    {
        $own = $this->sentEmail('mine1@jramirezcr.com');
        $before = $this->snapshot();

        $this->postJson('/webhooks/brevo', [
            'event' => 'hard_bounce',
            'email' => $own->prospect->email,
        ])->assertOk()->assertJson(['message' => 'Ignored: message not sent by this instance']);

        $this->assertSame($before, $this->snapshot());
    }

    public function test_own_event_is_stored_and_processed_when_webhook_id_has_brackets_and_stored_id_does_not(): void
    {
        $own = $this->sentEmail('mine1@jramirezcr.com');

        $this->postJson('/webhooks/brevo', [
            'event' => 'opened',
            'email' => $own->prospect->email,
            'message-id' => '<mine1@jramirezcr.com>',
        ])->assertOk()->assertJson(['message' => 'OK']);

        $this->assertDatabaseHas('processed_webhook_events', ['event_key' => 'opened:<mine1@jramirezcr.com>']);
        $this->assertNotNull($own->fresh()->opened_at);
    }

    public function test_own_event_matches_stored_id_with_brackets_and_different_case(): void
    {
        $own = $this->sentEmail('<MineTwo@mail.jramirezcr.com>');

        $this->postJson('/webhooks/brevo', [
            'event' => 'click',
            'email' => $own->prospect->email,
            'message-id' => '<minetwo@mail.jramirezcr.com>',
        ])->assertOk()->assertJson(['message' => 'OK']);

        $this->assertDatabaseHas('processed_webhook_events', ['event_key' => 'click:<minetwo@mail.jramirezcr.com>']);
        $this->assertNotNull($own->fresh()->clicked_at);
    }

    public function test_own_hard_bounce_still_suppresses_the_prospect(): void
    {
        $own = $this->sentEmail('mine3@jramirezcr.com');

        $this->postJson('/webhooks/brevo', [
            'event' => 'hard_bounce',
            'email' => $own->prospect->email,
            'message-id' => '<mine3@jramirezcr.com>',
        ])->assertOk();

        $this->assertDatabaseHas('processed_webhook_events', ['event_key' => 'hard_bounce:<mine3@jramirezcr.com>']);
        $this->assertTrue(SuppressionListEntry::query()->where('email', $own->prospect->email)->where('reason', 'bounce')->exists());
    }

    public function test_own_soft_bounce_is_still_suppressed(): void
    {
        $own = $this->sentEmail('mine4@jramirezcr.com');

        $this->postJson('/webhooks/brevo', [
            'event' => 'soft_bounce',
            'email' => $own->prospect->email,
            'message-id' => '<mine4@jramirezcr.com>',
        ])->assertOk();

        $this->assertTrue(SuppressionListEntry::query()->where('email', $own->prospect->email)->where('reason', 'bounce')->exists());
    }

    public function test_duplicate_own_event_is_still_detected(): void
    {
        $own = $this->sentEmail('mine5@jramirezcr.com');
        $payload = ['event' => 'delivered', 'email' => $own->prospect->email, 'message-id' => '<mine5@jramirezcr.com>'];

        $this->postJson('/webhooks/brevo', $payload)->assertOk()->assertJson(['message' => 'OK']);
        $this->postJson('/webhooks/brevo', $payload)->assertOk()->assertJson(['message' => 'Already processed']);

        $this->assertSame(1, DB::table('processed_webhook_events')->count());
    }

    public function test_legacy_email_without_stored_id_is_accepted_by_recipient(): void
    {
        $legacy = $this->sentEmail('');
        $legacy->update(['provider_message_id' => null]);

        $this->postJson('/webhooks/brevo', [
            'event' => 'unsubscribed',
            'email' => $legacy->prospect->email,
            'message-id' => '<legacy-unsub@jramirezcr.com>',
        ])->assertOk()->assertJson(['message' => 'OK']);

        $this->assertDatabaseHas('processed_webhook_events', ['event_key' => 'unsubscribed:<legacy-unsub@jramirezcr.com>']);
        $this->assertTrue(SuppressionListEntry::query()->where('email', $legacy->prospect->email)->where('reason', 'unsubscribe')->exists());
    }

    public function test_legacy_fallback_does_not_claim_a_sibling_event_when_the_local_send_has_an_id(): void
    {
        $own = $this->sentEmail('mine-legacy@jramirezcr.com');

        $this->postJson('/webhooks/brevo', [
            'event' => 'hard_bounce',
            'email' => $own->prospect->email,
            'message-id' => '<sibling-legacy@jramirezcr.com>',
        ])->assertOk()->assertJson(['message' => 'Ignored: message not sent by this instance']);

        $this->assertSame(0, DB::table('processed_webhook_events')->count());
        $this->assertFalse(SuppressionListEntry::query()->where('email', $own->prospect->email)->exists());
    }

    public function test_delivered_event_for_own_message_is_attributed(): void
    {
        $own = $this->sentEmail('delivered1@jramirezcr.com');

        $this->postJson('/webhooks/brevo', [
            'event' => 'delivered',
            'email' => $own->prospect->email,
            'message-id' => '<delivered1@jramirezcr.com>',
        ])->assertOk()->assertJson(['message' => 'OK']);

        $this->assertDatabaseHas('processed_webhook_events', ['event_key' => 'delivered:<delivered1@jramirezcr.com>']);
    }

    public function test_controller_still_relays_to_siblings_before_the_ownership_filter(): void
    {
        Queue::fake();
        config([
            'services.brevo.forward_urls' => [
                'https://scan3.jramirez.cc/webhooks/brevo',
                'https://scan4.jramirez.cc/webhooks/brevo',
            ],
        ]);

        $this->postJson('/webhooks/brevo', [
            'event' => 'hard_bounce',
            'email' => 'sibling@example.org',
            'message-id' => '<not-ours@jramirezcr.com>',
        ])->assertOk()->assertJson(['message' => 'Ignored: message not sent by this instance']);

        Queue::assertPushed(ForwardBrevoWebhookJob::class, 2);
        $this->assertSame(0, DB::table('processed_webhook_events')->count());
    }
}
