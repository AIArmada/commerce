<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\EntryPoints\Http;

use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final readonly class BatchSignalController
{
    public function __construct(private AcceptSignalInbox $acceptance, private SignalsIngestionRequestValidator $validator) {}

    public function browser(Request $request): JsonResponse
    {
        return $this->collect($request, false);
    }

    public function trusted(Request $request): JsonResponse
    {
        return $this->collect($request, true);
    }

    private function collect(Request $request, bool $trusted): JsonResponse
    {
        $maxEvents = max(1, min(1000, (int) config('signals.ingestion.batch.max_events', 100)));
        $envelope = $request->validate([
            'write_key' => ['required', 'string', 'max:255'],
            'events' => ['required', 'array', 'list', 'min:1', 'max:' . $maxEvents],
        ]);
        $key = (string) $envelope['write_key'];
        $events = $envelope['events'];
        $this->validator->assertBatchEnvelope($request, $key, count($events), $trusted);
        $property = $trusted ? $this->validator->resolveTrustedProperty($key) : $this->validator->resolveTrackedProperty($request, $key);
        $receipts = [];

        foreach ($events as $index => $event) {
            try {
                if (! is_array($event) || array_is_list($event) || array_key_exists('write_key', $event)) {
                    throw new InvalidArgumentException('Invalid event envelope.');
                }

                $event['write_key'] = $key;
                $this->validator->assertBatchEvent($event, $trusted);
                $payload = $trusted
                    ? SignalEventInput::trusted($event)->toEventPayload()
                    : SignalEventInput::browser($event, deferred: true);
                $receipts[] = ['index' => $index, ...$this->acceptance->accept($property, $payload, $trusted)];
            } catch (SignalConsentDenied) {
                $receipts[] = ['index' => $index, 'status' => 'rejected', 'code' => 'consent_denied'];
            } catch (ValidationException | InvalidArgumentException) {
                $receipts[] = ['index' => $index, 'status' => 'rejected', 'code' => 'invalid_event'];
            }
        }

        return response()->json(['receipts' => $receipts], 202);
    }
}
