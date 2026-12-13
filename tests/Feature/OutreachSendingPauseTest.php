<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ProspectEmailStatus;
use App\Enums\ProspectStatus;
use App\Jobs\SendScheduledProspectEmailsJob;
use App\Models\Category;
use App\Models\EmailTemplate;
use App\Models\Prospect;
use App\Models\ProspectEmail;
use App\Models\ProspectSequence;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class OutreachSendingPauseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        // Before booting: the scheduler's between() filter captures "now" when routes/console.php loads.
        Carbon::setTestNow(Carbon::parse('2026-12-14 10:00:00'));
        parent::setUp();
        config(['mail.provider' => 'brevo']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pendingEmail(): ProspectEmail
    {
        $category = Category::query()->create(['name' => 'Cat', 'slug' => 'cat-pause', 'search_query' => 'cat']);
        $template = EmailTemplate::query()->create(['name' => 'Paso 1', 'step' => 1, 'subject' => 'Hola', 'body_html' => '<p>Hola</p>', 'body_text' => 'Hola', 'is_active' => true]);
        $prospect = Prospect::query()->create(['category_id' => $category->id, 'company_name' => 'Empresa', 'email' => 'lead@empresa.test', 'email_quality' => 'high', 'status' => ProspectStatus::InSequence]);
        $sequence = ProspectSequence::query()->create(['prospect_id' => $prospect->id, 'current_step' => 0, 'started_at' => now()]);

        return ProspectEmail::query()->create([
            'prospect_id' => $prospect->id,
            'prospect_sequence_id' => $sequence->id,
            'email_template_id' => $template->id,
            'step' => 1,
            'scheduled_at' => now()->subHour(),
            'status' => ProspectEmailStatus::Pending,
        ]);
    }

    public function test_paused_outreach_sends_nothing_and_leaves_pending_rows_untouched(): void
    {
        Mail::fake();
        config(['prospecting.email.sending_enabled' => false]);
        $email = $this->pendingEmail();
        $before = (array) DB::table('prospect_emails')->where('id', $email->id)->first();

        dispatch_sync(new SendScheduledProspectEmailsJob);

        Mail::assertNothingSent();
        Mail::assertNothingOutgoing();
        $this->assertSame($before, (array) DB::table('prospect_emails')->where('id', $email->id)->first());
        $this->assertSame(0, DB::table('daily_email_stats')->count());
    }

    public function test_enabled_outreach_still_sends_by_default(): void
    {
        Mail::fake();
        $email = $this->pendingEmail();

        $this->assertTrue((bool) config('prospecting.email.sending_enabled'));
        dispatch_sync(new SendScheduledProspectEmailsJob);

        $this->assertSame(ProspectEmailStatus::Sent, $email->fresh()->status);
    }

    public function test_scheduler_skips_the_normal_send_job_while_paused(): void
    {
        $events = fn () => collect(app(Schedule::class)->events())
            ->filter(fn ($event): bool => str_contains((string) $event->description, 'SendScheduledProspectEmailsJob'));

        config(['prospecting.email.sending_enabled' => false]);
        $this->assertTrue($events()->isNotEmpty());
        $this->assertTrue($events()->every(fn ($event): bool => ! $event->filtersPass(app())));

        config(['prospecting.email.sending_enabled' => true]);
        $this->assertTrue($events()->contains(fn ($event): bool => $event->filtersPass(app())));
    }

    public function test_outage_reprocess_schedule_is_paused_by_default(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event): bool => str_contains((string) $event->description, 'SendOutageReprocessBatchJob'));

        config(['prospecting.outage_reprocess.enabled' => false]);
        $this->assertCount(1, $events);
        $this->assertFalse($events->first()->filtersPass(app()));

        config(['prospecting.outage_reprocess.enabled' => true]);
        $this->assertTrue($events->first()->filtersPass(app()));
    }
}
