<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ProspectEmailStatus;
use App\Enums\ProspectStatus;
use App\Models\Category;
use App\Models\EmailTemplate;
use App\Models\ProcessedWebhookEvent;
use App\Models\Prospect;
use App\Models\ProspectEmail;
use App\Models\ProspectSequence;
use App\Models\SuppressionListEntry;
use App\Services\Prospecting\OutageReprocessGuard;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OutageReprocessHardBounceBreakerTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    private EmailTemplate $template;

    private int $counter = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-22 10:00:00'));

        config([
            'prospecting.outage_reprocess.bounce_rate_stop' => 0.03,
            'prospecting.outage_reprocess.spam_rate_stop' => 0.001,
            'prospecting.outage_reprocess.breaker_min_sample' => 100,
        ]);

        $this->category = Category::query()->create(['name' => 'Logistica', 'slug' => 'logistica-hb', 'search_query' => 'logistica']);
        $this->template = EmailTemplate::query()->create([
            'name' => 'Paso 1',
            'step' => 1,
            'subject' => 'Asunto',
            'body_html' => '<p>Hola</p>',
            'body_text' => 'Hola',
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $prospect
     */
    private function reprocessed(string $messageId, array $prospect = []): ProspectEmail
    {
        $this->counter++;

        $p = Prospect::query()->create(array_merge([
            'category_id' => $this->category->id,
            'company_name' => 'Empresa '.$this->counter,
            'email' => "hb{$this->counter}@d{$this->counter}.example.org",
            'email_quality' => 'high',
            'status' => ProspectStatus::InSequence,
        ], $prospect));

        $s = ProspectSequence::query()->create([
            'prospect_id' => $p->id,
            'current_step' => 1,
            'started_at' => now()->subDays(10),
        ]);

        return ProspectEmail::query()->create([
            'prospect_id' => $p->id,
            'prospect_sequence_id' => $s->id,
            'email_template_id' => $this->template->id,
            'step' => 1,
            'scheduled_at' => now()->subDay(),
            'sent_at' => now()->subDay(),
            'status' => ProspectEmailStatus::Sent,
            'provider_message_id' => $messageId,
            'reprocessed_at' => now()->subDay(),
            'reprocess_mailer' => 'brevo_backlog',
        ]);
    }

    /**
     * @return array<int, ProspectEmail>
     */
    private function reprocessedMany(int $count, string $prefix = 'm'): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            // brevo_backlog stores the id without angle brackets.
            $rows[] = $this->reprocessed("{$prefix}{$i}@jramirezcr.com");
        }

        return $rows;
    }

    private function event(string $type, string $messageId): void
    {
        ProcessedWebhookEvent::query()->create(['event_key' => $type.':<'.$messageId.'>']);
    }

    /**
     * @return array<string, mixed>
     */
    private function circuit(): array
    {
        return app(OutageReprocessGuard::class)->circuitStatus();
    }

    public function test_config_default_min_sample_is_100(): void
    {
        $config = require base_path('config/prospecting.php');

        $this->assertSame(100, $config['outage_reprocess']['breaker_min_sample']);
        $this->assertSame(0.03, $config['outage_reprocess']['bounce_rate_stop']);
    }

    public function test_soft_bounce_and_blocked_do_not_trip_the_breaker(): void
    {
        $rows = $this->reprocessedMany(100);
        $this->event('soft_bounce', 'm0@jramirezcr.com');
        $this->event('blocked', 'm1@jramirezcr.com');
        $rows[0]->prospect->update(['bounce_count' => 1, 'status' => ProspectStatus::Bounced]);
        SuppressionListEntry::query()->create(['email' => $rows[1]->prospect->email, 'reason' => 'bounce', 'suppressed_at' => now()]);

        $circuit = $this->circuit();

        $this->assertSame(100, $circuit['sent']);
        $this->assertSame(0, $circuit['bounced']);
        $this->assertSame(0.0, $circuit['bounce_rate']);
        $this->assertFalse($circuit['tripped']);
    }

    public function test_hard_bounce_counts_even_with_angle_brackets_and_trips_above_100_and_3_percent(): void
    {
        $this->reprocessedMany(100);
        foreach ([0, 1, 2, 3] as $i) {
            $this->event('hard_bounce', "m{$i}@jramirezcr.com");
        }

        $circuit = $this->circuit();

        $this->assertSame(100, $circuit['sent']);
        $this->assertSame(4, $circuit['bounced']);
        $this->assertSame(0.04, $circuit['bounce_rate']);
        $this->assertTrue($circuit['tripped']);
        $this->assertSame('bounce_rate', $circuit['reason']);
    }

    public function test_hard_bounce_below_min_sample_does_not_trip(): void
    {
        $this->reprocessedMany(30);
        foreach ([0, 1, 2] as $i) {
            $this->event('hard_bounce', "m{$i}@jramirezcr.com");
        }

        $circuit = $this->circuit();

        $this->assertSame(30, $circuit['sent']);
        $this->assertSame(3, $circuit['bounced']);
        $this->assertSame(0.1, $circuit['bounce_rate']);
        $this->assertFalse($circuit['tripped']);
    }

    public function test_hard_bounce_of_another_message_is_not_counted(): void
    {
        $this->reprocessedMany(100);
        $this->event('hard_bounce', 'someone-else@jramirezcr.com');

        $circuit = $this->circuit();

        $this->assertSame(0, $circuit['bounced']);
        $this->assertFalse($circuit['tripped']);
    }

    public function test_spam_rate_breaker_is_unchanged(): void
    {
        $rows = $this->reprocessedMany(10);
        SuppressionListEntry::query()->create(['email' => $rows[0]->prospect->email, 'reason' => 'complaint', 'suppressed_at' => now()]);

        $circuit = $this->circuit();

        $this->assertSame(1, $circuit['complaints']);
        $this->assertTrue($circuit['tripped']);
        $this->assertSame('spam_rate', $circuit['reason']);
    }
}
