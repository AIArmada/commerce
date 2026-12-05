<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Venues\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Data\FacilityAvailability;
use AIArmada\Events\Features\Venues\Models\FacilityType;
use AIArmada\Events\Features\Venues\Models\Venue;
use AIArmada\Events\Features\Venues\Models\VenueFacility;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;
use RuntimeException;

final class SyncVenueFacilitiesAction
{
    /**
     * @param  array<int, array{code: string, availability?: FacilityAvailability|string, visibility?: string}>  $facilities
     */
    public function handle(Venue $venue, array $facilities): int
    {
        return OwnerContext::withOwner(null, fn (): int => $this->sync($venue, $facilities));
    }

    /**
     * @param  array<int, array{code: string, availability?: FacilityAvailability|string, visibility?: string}>  $facilities
     */
    private function sync(Venue $venue, array $facilities): int
    {
        if (! $venue->exists || $venue->getKey() === null || ! Venue::query()->whereKey($venue->getKey())->exists()) {
            throw new InvalidArgumentException('A persisted venue is required to sync venue facilities.');
        }

        $codes = array_unique(array_map(fn (array $f): string => $f['code'], $facilities));

        /** @var Collection<string, FacilityType> $types */
        $types = FacilityType::query()
            ->where('is_active', true)
            ->whereIn('code', $codes)
            ->get()
            ->keyBy(fn (FacilityType $t): string => $t->code);

        $unknown = array_diff($codes, $types->keys()->all());

        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown facility codes: ' . implode(', ', $unknown));
        }

        $synced = 0;

        $connection = $venue->getConnection();
        if ((new Venue)->getConnection() !== $connection || (new VenueFacility)->getConnection() !== $connection || (new FacilityType)->getConnection() !== $connection) {
            throw new RuntimeException('Venue facilities and their venue must share a database connection.');
        }

        $connection->transaction(function () use ($venue, $facilities, $types, &$synced): void {
            Venue::query()->whereKey($venue->getKey())->lockForUpdate()->firstOrFail();

            $existing = VenueFacility::query()
                ->where('venue_id', $venue->getKey())
                ->whereNull('venue_space_id')
                ->get()
                ->keyBy(fn (VenueFacility $vf): string => $vf->facility_type_id);

            $incomingIds = [];

            foreach ($facilities as $facility) {
                $type = $types->get($facility['code']) ?? throw new InvalidArgumentException('Unknown facility code: ' . $facility['code']);

                $row = VenueFacility::query()->firstOrNew(
                    [
                        'venue_id' => $venue->getKey(),
                        'facility_type_id' => $type->getKey(),
                        'venue_space_id' => null,
                    ],
                    [
                        'availability' => $facility['availability'] ?? 'available',
                        'visibility' => $facility['visibility'] ?? 'public',
                        'quantity' => null,
                        'capacity' => null,
                        'is_free' => null,
                        'fee_amount' => null,
                        'currency' => null,
                        'location_label' => null,
                        'notes' => null,
                        'verified_at' => null,
                    ],
                );

                if (! $row->save()) {
                    throw new RuntimeException('Venue facility persistence was cancelled.');
                }

                $incomingIds[] = $type->getKey();
                $synced++;
            }

            $toRemove = $existing->keys()->diff($incomingIds);

            if ($toRemove->isNotEmpty()) {
                VenueFacility::query()
                    ->where('venue_id', $venue->getKey())
                    ->whereNull('venue_space_id')
                    ->whereIn('facility_type_id', $toRemove->all())
                    ->get()
                    ->each(function (VenueFacility $row): void {
                        if ($row->delete() !== true) {
                            throw new RuntimeException('Venue facility deletion was cancelled.');
                        }
                    });
            }
        });

        return $synced;
    }
}
