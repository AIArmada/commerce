<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Registrations\Actions;

use AIArmada\Events\Features\Registrations\Data\RegistrationCheckoutMetadata;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final readonly class MergeEventRegistrationMetadataAction
{
    /** @param  list<string>  $registrationIds */
    public function handle(string $eventId, array $registrationIds, RegistrationCheckoutMetadata $data): void
    {
        foreach ([$eventId, ...$registrationIds] as $id) {
            if (! Str::isUuid($id)) {
                throw new InvalidArgumentException('Invalid checkout event or registration identifier.');
            }
        }

        $ids = array_values(array_unique($registrationIds));
        sort($ids, SORT_STRING);

        $class = ModelResolver::registrationClass();
        $connection = (new $class)->getConnection();

        $connection->transaction(function () use ($class, $connection, $eventId, $ids, $data): void {
            $event = EventWriteGuard::findOrFail($eventId, lockForUpdate: true);

            if ($event->getConnection() !== $connection) {
                throw new LogicException('Event and registrations must share a database connection.');
            }

            foreach (array_chunk($ids, 200) as $chunk) {
                $rows = $class::query()->where('event_id', $eventId)
                    ->whereKey($chunk)->orderBy('id')->lockForUpdate()->get();

                if ($rows->count() !== count($chunk)) {
                    throw new InvalidArgumentException('One or more registrations do not belong to the selected event.');
                }

                foreach ($rows as $registration) {
                    if (! $registration instanceof EventRegistration) {
                        throw new LogicException('Invalid configured registration model.');
                    }

                    $metadata = $registration->metadata ?? [];
                    $metadata['event_checkout'] = $this->mergeEvidence(
                        $metadata['event_checkout'] ?? [],
                        ['batch_id' => $data->batchId, 'agreement' => $data->agreement],
                    );

                    $registration->metadata = $metadata;

                    if ($registration->isDirty('metadata') && ! $registration->save()) {
                        throw new RuntimeException('Checkout metadata persistence was vetoed.');
                    }
                }
            }
        });
    }

    /**
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private function mergeEvidence(mixed $existing, array $incoming): array
    {
        if (! is_array($existing)) {
            throw new LogicException('Existing checkout evidence is not an object.');
        }

        foreach ($incoming as $key => $value) {
            if (! array_key_exists($key, $existing)) {
                $existing[$key] = $value;

                continue;
            }

            if (is_array($value) && is_array($existing[$key]) && ! array_is_list($value) && ! array_is_list($existing[$key])) {
                $existing[$key] = $this->mergeEvidence($existing[$key], $value);

                continue;
            }

            if ($existing[$key] !== $value) {
                throw new LogicException('Existing checkout evidence cannot be overwritten.');
            }
        }

        return $existing;
    }
}
