<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ForwardBrevoWebhookJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BrevoWebhookForwardingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function payload(string $messageId = '<msg-1@test>'): array
    {
        return [
            'event' => 'opened',
            'email' => 'nobody@invalid.test',
            'message-id' => $messageId,
        ];
    }

    public function test_forwards_to_every_sibling_except_itself(): void
    {
        Queue::fake();

        config([
            'app.url' => 'https://scan3.jramirez.cc',
            'services.brevo.forward_urls' => [
                'https://scan2.jramirez.cc/webhooks/brevo',
                'https://SCAN3.jramirez.cc/webhooks/brevo',
                'https://scan4.jramirez.cc/webhooks/brevo',
            ],
        ]);

        $this->postJson('/webhooks/brevo', $this->payload())->assertOk();

        Queue::assertPushed(ForwardBrevoWebhookJob::class, 2);
        Queue::assertPushed(
            ForwardBrevoWebhookJob::class,
            fn (ForwardBrevoWebhookJob $job): bool => $job->targetUrl === 'https://scan2.jramirez.cc/webhooks/brevo'
                && $job->sourceHost === 'scan3.jramirez.cc'
                && $job->payload['message-id'] === '<msg-1@test>',
        );
        Queue::assertPushed(
            ForwardBrevoWebhookJob::class,
            fn (ForwardBrevoWebhookJob $job): bool => $job->targetUrl === 'https://scan4.jramirez.cc/webhooks/brevo',
        );
    }

    public function test_does_not_forward_a_request_that_was_already_forwarded(): void
    {
        Queue::fake();

        config([
            'app.url' => 'https://scan3.jramirez.cc',
            'services.brevo.forward_urls' => ['https://scan2.jramirez.cc/webhooks/brevo'],
        ]);

        $this->postJson('/webhooks/brevo', $this->payload(), [
            ForwardBrevoWebhookJob::FORWARDED_BY_HEADER => 'scan3.jramirez.cc',
        ])->assertOk();

        Queue::assertNothingPushed();
    }

    public function test_does_not_forward_when_no_urls_are_configured(): void
    {
        Queue::fake();

        config([
            'app.url' => 'https://scan3.jramirez.cc',
            'services.brevo.forward_urls' => [],
        ]);

        $this->postJson('/webhooks/brevo', $this->payload())->assertOk();

        Queue::assertNothingPushed();
    }

    public function test_forward_job_posts_payload_with_loop_header_and_token(): void
    {
        Http::fake(['*' => Http::response(['message' => 'OK'], 200)]);

        (new ForwardBrevoWebhookJob(
            'https://scan2.jramirez.cc/webhooks/brevo',
            $this->payload(),
            'tok_test',
            'scan3.jramirez.cc',
        ))->handle();

        Http::assertSent(fn ($request): bool => $request->url() === 'https://scan2.jramirez.cc/webhooks/brevo'
            && $request->method() === 'POST'
            && $request->hasHeader('X-Webhook-Forwarded-By', 'scan3.jramirez.cc')
            && $request->hasHeader('X-Brevo-Token', 'tok_test')
            && $request['message-id'] === '<msg-1@test>');
    }

    public function test_forward_job_throws_on_non_2xx_so_the_queue_retries(): void
    {
        Http::fake(['*' => Http::response('boom', 500)]);

        $job = new ForwardBrevoWebhookJob('https://scan2.jramirez.cc/webhooks/brevo', $this->payload(), null, 'scan3.jramirez.cc');

        $this->expectException(\RuntimeException::class);
        $job->handle();
    }
}
