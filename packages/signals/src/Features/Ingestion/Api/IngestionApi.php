<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

interface IngestionApi
{
    /** @return class-string */
    public function trackedPropertyModelClass(): string;

    /** @return class-string */
    public function signalIdentityModelClass(): string;

    /** @return class-string */
    public function signalSessionModelClass(): string;

    /** @return class-string */
    public function signalEventModelClass(): string;

    public function trackedPropertyOwnerScopingEnabled(): bool;

    public function hasWritableTrackedProperty(): bool;

    public function trackedPropertyOwnerTypeColumn(): string;

    public function trackedPropertyOwnerIdColumn(): string;

    public function trackedPropertyTable(): string;

    /** @return array<string, mixed>|null */
    public function trackedPropertyAttributesForExperimentOwner(
        string | int | null $trackedPropertyId,
        string | int | null $experimentOwnerType,
        string | int | null $experimentOwnerId,
        bool $experimentOwnerScopingEnabled,
        bool $experimentOwnerAccessible,
    ): ?array;

    public function trackedPropertyNameForExperimentOwner(
        string | int | null $trackedPropertyId,
        string | int | null $experimentOwnerType,
        string | int | null $experimentOwnerId,
        bool $experimentOwnerScopingEnabled,
        bool $experimentOwnerAccessible,
    ): ?string;
}
