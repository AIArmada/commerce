<?php

declare(strict_types=1);

namespace AIArmada\Growth\Api;

use AIArmada\Growth\Models\Experiment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

interface TrackedPropertyAccess
{
    public function trackedPropertyOwnerScopingEnabled(): bool;

    public function hasWritableTrackedProperty(): bool;

    public function trackedPropertyOwnerTypeColumn(): string;

    public function trackedPropertyOwnerIdColumn(): string;

    public function trackedPropertyForExperiment(Experiment $experiment): ?Model;

    public function trackedPropertyNameForExperiment(Experiment $experiment): ?string;

    /**
     * @param  Builder<Experiment>  $query
     * @return Builder<Experiment>
     */
    public function filterExperimentsByTrackedPropertyName(Builder $query, string $search): Builder;
}
