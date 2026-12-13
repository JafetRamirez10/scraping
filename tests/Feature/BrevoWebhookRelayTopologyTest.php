<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ForwardBrevoWebhookJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Phase 1 topology: account 7fe2fd001 calls scan2, account c1e24d001 calls scan3.
 * scan2 relays to scan3+scan4, scan3 relays to scan2+scan4, and a relayed request
 * (X-Webhook-Forwarded-By) is never relayed again, so there is no loop and no double forward.
 */
class BrevoWebhookRelayTopologyTest extends TestCase
{
    use RefreshDatabase;

    private const SCAN2 = 'https://scan2.jramirez.cc/webhooks/brevo';

    private const SCAN3 = 'https://scan3.jramirez.cc/webhooks/brevo';

    private const SCAN4 = 'https://scan4.jramirez.cc/webhooks/brevo';

    private function actAs(string $instance): void
    {
        $forward = [
            'scan2' => [self::SCAN3, self::SCAN4],
            'scan3' => [self::SCAN2, self::SCAN4],
            'scan4' => [],
        ][$instance];

        config([
            'app.url' => 'https://'.$instance.'.jramirez.cc',
            'services.brevo.forward_urls' => $forward,
            'services.brevo.webhook_secret' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $id): array
    {
        return ['event' => 'delivered', 'email' => 'nobody@invalid.test', 'message-id' => $id];
    }

    public function test_brevo_7fe2fd001_hits_scan2_which_relays_once_to_scan3_and_scan4(): void
    {
        Queue::fake();
        $this->actAs('scan2');

        $this->postJson('/webhooks/brevo', $this->payload('<a@7fe2fd001>'))->assertOk();

        Queue::assertPushed(ForwardBrevoWebhookJob::class, 2);
        Queue::assertPushed(ForwardBrevoWebhookJob::class, fn ($job): bool => $job->targetUrl === self::SCAN3 && $job->sourceHost === 'scan2.jramirez.cc');
        Queue::assertPushed(ForwardBrevoWebhookJob::class, fn ($job): bool => $job->targetUrl === self::SCAN4 && $job->sourceHost === 'scan2.jramirez.cc');
        Queue::assertNotPushed(ForwardBrevoWebhookJob::class, fn ($job): bool => $job->targetUrl === self::SCAN2);
    }

    public function test_brevo_c1e24d001_hits_scan3_which_relays_once_to_scan2_and_scan4(): void
    {
        Queue::fake();
        $this->actAs('scan3');

        $this->postJson('/webhooks/brevo', $this->payload('<b@c1e24d001>'))->assertOk();

        Queue::assertPushed(ForwardBrevoWebhookJob::class, 2);
        Queue::assertPushed(ForwardBrevoWebhookJob::class, fn ($job): bool => $job->targetUrl === self::SCAN2 && $job->sourceHost === 'scan3.jramirez.cc');
        Queue::assertPushed(ForwardBrevoWebhookJob::class, fn ($job): bool => $job->targetUrl === self::SCAN4 && $job->sourceHost === 'scan3.jramirez.cc');
    }

    public function test_relayed_requests_are_never_relayed_again_on_any_instance(): void
    {
        foreach (['scan2' => 'scan3.jramirez.cc', 'scan3' => 'scan2.jramirez.cc', 'scan4' => 'scan2.jramirez.cc'] as $instance => $from) {
            Queue::fake();
            $this->actAs($instance);

            $this->postJson('/webhooks/brevo', $this->payload('<relayed-'.$instance.'>'), [
                ForwardBrevoWebhookJob::FORWARDED_BY_HEADER => $from,
            ])->assertOk();

            Queue::assertNothingPushed();
        }
    }

    public function test_end_to_end_scan2_relay_reaches_scan3_and_stops_there(): void
    {
        Http::fake(['*' => Http::response(['message' => 'OK'], 200)]);
        Queue::fake();
        $this->actAs('scan2');
        $this->postJson('/webhooks/brevo', $this->payload('<e2e@7fe2fd001>'))->assertOk();

        $jobs = Queue::pushed(ForwardBrevoWebhookJob::class);
        $this->assertCount(2, $jobs);
        $jobs->each(fn (ForwardBrevoWebhookJob $job) => $job->handle());

        $sent = Http::recorded()->map(fn ($pair): HttpRequest => $pair[0]);
        $this->assertCount(2, $sent);
        $toScan3 = $sent->first(fn (HttpRequest $r): bool => $r->url() === self::SCAN3);
        $this->assertTrue($toScan3->hasHeader(ForwardBrevoWebhookJob::FORWARDED_BY_HEADER, 'scan2.jramirez.cc'));

        // Replay what scan3 receives: it processes the event but relays nothing (no loop to scan2, no 2nd copy to scan4).
        Queue::fake();
        $this->actAs('scan3');
        $this->postJson('/webhooks/brevo', $toScan3->data(), [
            ForwardBrevoWebhookJob::FORWARDED_BY_HEADER => $toScan3->header(ForwardBrevoWebhookJob::FORWARDED_BY_HEADER)[0],
        ])->assertOk();
        Queue::assertNothingPushed();
    }
}
