<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Platform;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Signals\Features\Ingestion\Api\PropertyAdministration;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class TrackedPropertyMutationGuard
{
    public function __construct(
        private readonly SignalsModelReferenceGuard $referenceGuard,
        private readonly PropertyAdministration $properties,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function sanitize(array $data, string $field = 'tracked_property_id'): array
    {
        $data[$field] = $this->sanitizeTrackedPropertyId($data[$field] ?? null, $field);

        return $data;
    }

    private function sanitizeTrackedPropertyId(mixed $trackedPropertyId, string $field): ?string
    {
        if ($trackedPropertyId === null || $trackedPropertyId === '') {
            return null;
        }

        if (! is_string($trackedPropertyId) || ! Str::isUuid($trackedPropertyId)) {
            throw ValidationException::withMessages([
                $field => 'Selected tracked property is not accessible.',
            ]);
        }

        try {
            $this->referenceGuard->findOrFail(
                ModelClassGuard::assertModelClass($this->properties->trackedPropertyModelClass()),
                $trackedPropertyId,
                includeGlobal: false,
                message: 'Selected tracked property is not accessible.',
            );
        } catch (AuthorizationException | InvalidArgumentException) {
            throw ValidationException::withMessages([
                $field => 'Selected tracked property is not accessible.',
            ]);
        }

        return $trackedPropertyId;
    }
}
