<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Prospecting\HandleBrevoWebhookAction;
use App\Jobs\ForwardBrevoWebhookJob;
use App\Models\ProcessedWebhookEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class HandleBrevoWebhookController extends Controller
{
    public function __construct(
        private readonly HandleBrevoWebhookAction $handleWebhook,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $secret = config('services.brevo.webhook_secret');

        if ($secret && $request->header('X-Brevo-Token') !== $secret) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $this->forwardToSiblings($request);

        // Ownership filter runs after relaying, so siblings still receive their own events.
        if (! $this->handleWebhook->belongsToThisApp($request->all())) {
            return response()->json(['message' => 'Ignored: message not sent by this instance']);
        }

        $event = (string) ($request->input('event') ?? '');
        $messageId = (string) ($request->input('message-id') ?? $request->input('messageId') ?? 'unknown');
        $eventKey = $event . ':' . $messageId;

        if (ProcessedWebhookEvent::query()->where('event_key', $eventKey)->exists()) {
            return response()->json(['message' => 'Already processed']);
        }

        ProcessedWebhookEvent::query()->create(['event_key' => $eventKey]);

        try {
            $this->handleWebhook->execute($event, $request->all());
        } catch (\Throwable $exception) {
            Log::error('Brevo webhook processing failed', [
                'event' => $event,
            ]);
        }

        return response()->json(['message' => 'OK']);
    }

    /**
     * Relay the webhook to the sibling instances listed in services.brevo.forward_urls
     * (they share one Brevo account, so Brevo only calls this instance).
     * Never relays a request that was itself relayed, and never relays to this host.
     */
    private function forwardToSiblings(Request $request): void
    {
        if ($request->hasHeader(ForwardBrevoWebhookJob::FORWARDED_BY_HEADER)) {
            return;
        }

        $urls = (array) config('services.brevo.forward_urls', []);

        if ($urls === []) {
            return;
        }

        $selfHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $token = $request->header('X-Brevo-Token');
        $payload = $request->all();

        foreach (array_unique($urls) as $url) {
            $parts = parse_url((string) $url);
            $host = strtolower((string) ($parts['host'] ?? ''));

            if ($host === '' || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
                continue;
            }

            if ($host === $selfHost) {
                continue;
            }

            try {
                ForwardBrevoWebhookJob::dispatch(
                    (string) $url,
                    $payload,
                    is_string($token) ? $token : null,
                    $selfHost,
                );
            } catch (\Throwable $exception) {
                Log::error('Brevo webhook forward could not be queued', [
                    'target_host' => $host,
                ]);
            }
        }
    }
}
