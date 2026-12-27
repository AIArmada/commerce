<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\EntryPoints\Http;

use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Support\HttpRequestSessionMetadata;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final readonly class BrowserEventController
{
    public function __construct(
        private IngestSignalEvent $action,
        private SignalsIngestionRequestValidator $requestValidator,
        private HttpRequestSessionMetadata $sessionMetadata,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $payload = SignalEventInput::browser($request->all());

        $this->requestValidator->assertBrowserPayload(
            request: $request,
            writeKey: (string) $payload['write_key'],
            eventName: (string) $payload['event_name'],
        );
        $trackedProperty = $this->requestValidator->resolveTrackedProperty($request, (string) $payload['write_key']);
        $this->requestValidator->assertHeatmapRequestOrigin($request, $trackedProperty, $payload);
        $payload = $this->sessionMetadata->applyToBrowserPayload($payload, $this->sessionMetadata->capture($request, (string) $trackedProperty->id));

        try {
            $event = $this->action->handle($trackedProperty, $payload, trusted: false);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['payload' => $exception->getMessage()]);
        }

        return response()->json([
            'status' => 'ok',
            'data' => [
                'event_id' => $event->id,
                'tracked_property_id' => $trackedProperty->id,
                'identity_id' => $event->signal_identity_id,
                'session_id' => $event->signal_session_id,
            ],
        ], 202);
    }
}
