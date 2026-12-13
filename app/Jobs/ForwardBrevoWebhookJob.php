<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Re-posts a Brevo webhook payload to a sibling instance that shares the same Brevo account.
 */
class ForwardBrevoWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const FORWARDED_BY_HEADER = 'X-Webhook-Forwarded-By';

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [10, 60];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly string $targetUrl,
        public readonly array $payload,
        public readonly ?string $token,
        public readonly string $sourceHost,
    ) {}

    public function handle(): void
    {
        $headers = [self::FORWARDED_BY_HEADER => $this->sourceHost];

        if ($this->token !== null && $this->token !== '') {
            $headers['X-Brevo-Token'] = $this->token;
        }

        $response = Http::timeout(10)
            ->acceptJson()
            ->withHeaders($headers)
            ->post($this->targetUrl, $this->payload);

        if (! $response->successful()) {
            Log::warning('Brevo webhook forward got a non-2xx response', [
                'target_host' => parse_url($this->targetUrl, PHP_URL_HOST),
                'status' => $response->status(),
                'attempt' => $this->attempts(),
            ]);

            throw new RuntimeException('Brevo webhook forward failed with HTTP '.$response->status());
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Brevo webhook forward gave up', [
            'target_host' => parse_url($this->targetUrl, PHP_URL_HOST),
            'event' => $this->payload['event'] ?? null,
        ]);
    }
}
