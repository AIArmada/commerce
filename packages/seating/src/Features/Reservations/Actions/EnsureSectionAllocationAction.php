<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Reservations\Actions;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Seating\Exceptions\SectionCapacityExceededException;
use AIArmada\Seating\Features\Maps\Api\MapsApi;
use AIArmada\Seating\Features\Reservations\Models\SeatAllocation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;
use RuntimeException;

final readonly class EnsureSectionAllocationAction
{
    public function __construct(private MapsApi $maps) {}

    public function handle(
        string $sectionId,
        string $allocToType,
        string $allocToId,
        ?string $reference = null,
    ): SeatAllocation {
        return (new SeatAllocation)->getConnection()->transaction(function () use ($sectionId, $allocToType, $allocToId, $reference): SeatAllocation {
            $section = $this->maps->lockSection($sectionId);

            if ($section === null) {
                throw (new ModelNotFoundException)->setModel(ModelClassGuard::assertModelClass($this->maps->seatSectionModelClass()), [$sectionId]);
            }

            $activeCount = SeatAllocation::query()
                ->withoutOwnerScope()
                ->where('seat_section_id', $section->id)
                ->where('status', 'active')
                ->count();

            if ($activeCount >= $section->capacity) {
                throw new SectionCapacityExceededException(
                    sprintf('Section %s is at capacity (%d).', $section->name, $section->capacity)
                );
            }

            $allocation = new SeatAllocation([
                'seat_section_id' => $section->id,
                'allocated_to_type' => $allocToType,
                'allocated_to_id' => $allocToId,
                'reference' => $reference,
                'allocated_at' => CarbonImmutable::now(),
                'status' => 'active',
            ]);

            $config = SeatAllocation::ownerScopeConfig();
            $contextOwner = $config->enabled ? OwnerContext::resolveConfigured($config) : null;

            if ($config->enabled) {
                if (($section->ownerType === null) !== ($section->ownerId === null)) {
                    throw new InvalidArgumentException('The seat section has an incomplete owner tuple.');
                }

                if ($section->ownerType !== null && $section->ownerId !== null) {
                    $allocation->setAttribute('owner_type', $section->ownerType);
                    $allocation->setAttribute('owner_id', $section->ownerId);
                } elseif ($contextOwner !== null) {
                    $allocation->assignOwner($contextOwner);
                } else {
                    OwnerContext::assertResolvedOrExplicitGlobal($contextOwner);
                }
            }

            if (! $allocation->save()) {
                throw new RuntimeException('Seat allocation persistence was cancelled.');
            }

            return $allocation;
        });
    }
}
