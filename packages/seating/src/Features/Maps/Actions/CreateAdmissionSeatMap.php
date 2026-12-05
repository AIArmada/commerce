<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Maps\Actions;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Seating\Contracts\SeatingMode;
use AIArmada\Seating\Features\Maps\Models\Seat;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final readonly class CreateAdmissionSeatMap
{
    /** @param array<string, mixed> $seating */
    public function handle(Model $host, array $seating): SeatMap
    {
        $connection = $host->getConnection();

        if (! $host->exists || (new SeatMap)->getConnection() !== $connection || (new SeatSection)->getConnection() !== $connection || (new Seat)->getConnection() !== $connection) {
            throw new InvalidArgumentException('Seat-map creation requires a persisted host and a shared database connection.');
        }

        return $connection->transaction(function () use ($host, $seating): SeatMap {
            $locked = $host->newQuery()->whereKey($host->getKey())->lockForUpdate()->firstOrFail();

            if (! OwnerUiScope::canMutateHost($locked)) {
                throw new AuthorizationException('The seat-map host is not writable in the current owner scope.');
            }

            return $this->create($locked, $seating);
        });
    }

    /** @param  array<string, mixed>  $seating */
    private function create(Model $event, array $seating): SeatMap
    {
        $mapName = mb_trim((string) ($seating['map_name'] ?? 'Main seating map'));
        $mode = (string) ($seating['mode'] ?? SeatingMode::GeneralAdmission->value);
        $sections = (array) ($seating['sections'] ?? []);

        if (! in_array($mode, [SeatingMode::GeneralAdmission->value, SeatingMode::Assigned->value, SeatingMode::Hybrid->value], true)) {
            throw new InvalidArgumentException('Invalid seating map mode.');
        }

        if ($sections === []) {
            throw new InvalidArgumentException('At least one seating section is required.');
        }

        OwnerUiScope::resolveOwner(SeatMap::class);
        $map = SeatMap::query()->create([
            'seatable_type' => $event->getMorphClass(),
            'seatable_id' => $event->getKey(),
            'name' => $mapName !== '' ? $mapName : 'Main seating map',
            'slug' => Str::slug($mapName !== '' ? $mapName : 'main seating map'),
            'layout_metadata' => ['mode' => $mode],
        ]);

        if (! $map->exists) {
            throw new RuntimeException('Seat-map creation was cancelled.');
        }

        foreach (array_values($sections) as $sectionIndex => $section) {
            if (! is_array($section)) {
                throw new InvalidArgumentException('Invalid seating section.');
            }

            $name = mb_trim((string) ($section['name'] ?? ''));
            $capacity = max(1, (int) ($section['capacity'] ?? 0));
            $rows = max(1, (int) ($section['rows'] ?? 1));
            $seatsPerRow = max(1, (int) ($section['seats_per_row'] ?? $capacity));

            if ($name === '') {
                throw new InvalidArgumentException('Every seating section needs a name.');
            }

            if ($mode !== SeatingMode::GeneralAdmission->value && ($rows > 10000 || $seatsPerRow > 10000 || $rows * $seatsPerRow > 10000)) {
                throw new InvalidArgumentException('A seating section cannot exceed 10000 generated seats.');
            }

            if ($mode === SeatingMode::Assigned->value) {
                $capacity = $rows * $seatsPerRow;
            }

            $sectionModel = SeatSection::query()->create([
                'seat_map_id' => $map->getKey(),
                'name' => $name,
                'code' => Str::upper(mb_trim((string) ($section['code'] ?? 'SEC' . ($sectionIndex + 1)))),
                'sort_order' => $sectionIndex,
                'capacity' => $capacity,
                'color' => $section['color'] ?? null,
            ]);

            if (! $sectionModel->exists) {
                throw new RuntimeException('Seat-section creation was cancelled.');
            }

            if (! in_array($mode, [SeatingMode::Assigned->value, SeatingMode::Hybrid->value], true)) {
                continue;
            }

            for ($row = 1; $row <= $rows; $row++) {
                for ($column = 1; $column <= $seatsPerRow; $column++) {
                    $seat = Seat::query()->create([
                        'seat_section_id' => $sectionModel->getKey(),
                        'row_label' => $this->rowLabel($row),
                        'seat_label' => (string) $column,
                        'row_number' => $row,
                        'column_number' => $column,
                        'category' => 'standard',
                        'status' => 'available',
                    ]);

                    if (! $seat->exists) {
                        throw new RuntimeException('Seat creation was cancelled.');
                    }
                }
            }
        }

        return $map->load('sections');
    }

    private function rowLabel(int $row): string
    {
        $label = '';

        while ($row > 0) {
            $row--;
            $label = chr(65 + ($row % 26)) . $label;
            $row = intdiv($row, 26);
        }

        return $label;
    }
}
