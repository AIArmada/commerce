<?php

declare(strict_types=1);

namespace AIArmada\Growth\Api;

use Illuminate\Database\Eloquent\Builder;

interface TrackedPropertyAccess
{
    public function trackedPropertyOwnerScopingEnabled(): bool;

    public function hasWritableTrackedProperty(): bool;

    public function trackedPropertyOwnerTypeColumn(): string;

    public function trackedPropertyOwnerIdColumn(): string;

    public function trackedPropertySummaryForExperimentOwner(
        string | int | null $trackedPropertyId,
        string | int | null $experimentOwnerType,
        string | int | null $experimentOwnerId,
        bool $experimentOwnerScopingEnabled,
        bool $experimentOwnerAccessible,
    ): ?TrackedPropertySummary;

    public function trackedPropertyNameForExperimentOwner(
        string | int | null $trackedPropertyId,
        string | int | null $experimentOwnerType,
        string | int | null $experimentOwnerId,
        bool $experimentOwnerScopingEnabled,
        bool $experimentOwnerAccessible,
    ): ?string;

    /**
     * Documented Filament searchable seam. Takes and returns Builder<Experiment> so the
     * per-row owner correlation against the tracked-property table stays inside the
     * EXISTS subquery; it cannot be reduced to an ID list without losing that correlation.
     *
     * @param  Builder<\AIArmada\Growth\Models\Experiment>  $query
     * @return Builder<\AIArmada\Growth\Models\Experiment>
     */
    public function filterExperimentsByTrackedPropertyName(Builder $query, string $search): Builder;
}
