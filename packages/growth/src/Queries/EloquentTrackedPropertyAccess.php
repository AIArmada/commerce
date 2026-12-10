<?php

declare(strict_types=1);

namespace AIArmada\Growth\Queries;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleColumns;
use AIArmada\Growth\Api\TrackedPropertyAccess;
use AIArmada\Growth\Models\Experiment;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final readonly class EloquentTrackedPropertyAccess implements TrackedPropertyAccess
{
    public function trackedPropertyOwnerScopingEnabled(): bool
    {
        return TrackedProperty::ownerScopeConfig()->enabled;
    }

    public function hasWritableTrackedProperty(): bool
    {
        if (! TrackedProperty::ownerScopeConfig()->enabled) {
            return true;
        }

        return ExperimentOwnership::scopeOwner(TrackedProperty::query(), writable: true)->exists();
    }

    public function trackedPropertyOwnerTypeColumn(): string
    {
        return OwnerTupleColumns::forModelClass(TrackedProperty::class)->ownerTypeColumn;
    }

    public function trackedPropertyOwnerIdColumn(): string
    {
        return OwnerTupleColumns::forModelClass(TrackedProperty::class)->ownerIdColumn;
    }

    public function trackedPropertyForExperiment(Experiment $experiment): ?Model
    {
        $query = Experiment::ownerScopeConfig()->enabled
            ? OwnerUiScope::applyForRecordOwner(
                TrackedProperty::query(),
                $experiment,
                recordConfigKey: 'growth.owner',
                queryConfigKey: 'signals.owner',
            )
            : OwnerUiScope::apply(TrackedProperty::query());

        $trackedProperty = $query
            ->whereKey($experiment->tracked_property_id)
            ->first();

        return $trackedProperty instanceof TrackedProperty ? $trackedProperty : null;
    }

    public function trackedPropertyNameForExperiment(Experiment $experiment): ?string
    {
        $trackedProperty = $this->trackedPropertyForExperiment($experiment);

        if ($trackedProperty === null) {
            return null;
        }

        $name = $trackedProperty->getAttribute('name');

        return is_string($name) ? $name : (is_scalar($name) ? (string) $name : null);
    }

    /**
     * @param  Builder<Experiment>  $query
     * @return Builder<Experiment>
     */
    public function filterExperimentsByTrackedPropertyName(Builder $query, string $search): Builder
    {
        $normalizedSearch = mb_trim($search);

        if ($normalizedSearch === '') {
            return $query;
        }

        $experimentTable = $query->getModel()->getTable();
        $trackedPropertyTable = (new TrackedProperty)->getTable();

        $trackedPropertyQuery = TrackedProperty::query();

        $trackedPropertyQuery = $trackedPropertyQuery->withoutGlobalScope(OwnerScope::class);

        $trackedPropertyQuery = $trackedPropertyQuery
            ->selectRaw('1')
            ->whereColumn($trackedPropertyTable . '.id', $experimentTable . '.tracked_property_id');

        LikeSearch::whereLike($trackedPropertyQuery, $trackedPropertyTable . '.name', LikeSearch::contains($normalizedSearch));

        if (Experiment::ownerScopeConfig()->enabled) {
            return $query->whereExists(
                $this->scopeTrackedPropertyQueryToExperimentOwner(
                    $trackedPropertyQuery,
                    $trackedPropertyTable,
                    $experimentTable,
                ),
            );
        }

        return $query->whereExists(
            OwnerUiScope::apply($trackedPropertyQuery),
        );
    }

    /**
     * @param  Builder<TrackedProperty>  $query
     * @return Builder<TrackedProperty>
     */
    private function scopeTrackedPropertyQueryToExperimentOwner(
        Builder $query,
        string $trackedPropertyTable,
        string $experimentTable,
    ): Builder {
        $experimentOwnerColumns = OwnerTupleColumns::forModelClass(Experiment::class);
        $trackedPropertyOwnerColumns = OwnerTupleColumns::forModelClass(TrackedProperty::class);

        return $query->where(function (Builder $query) use ($experimentOwnerColumns, $experimentTable, $trackedPropertyOwnerColumns, $trackedPropertyTable): void {
            $query
                ->where(function (Builder $ownerMatchedQuery) use ($experimentOwnerColumns, $experimentTable, $trackedPropertyOwnerColumns, $trackedPropertyTable): void {
                    $ownerMatchedQuery
                        ->whereColumn(
                            $trackedPropertyTable . '.' . $trackedPropertyOwnerColumns->ownerTypeColumn,
                            $experimentTable . '.' . $experimentOwnerColumns->ownerTypeColumn,
                        )
                        ->whereColumn(
                            $trackedPropertyTable . '.' . $trackedPropertyOwnerColumns->ownerIdColumn,
                            $experimentTable . '.' . $experimentOwnerColumns->ownerIdColumn,
                        );
                })
                ->orWhere(function (Builder $globalQuery) use ($experimentOwnerColumns, $experimentTable, $trackedPropertyOwnerColumns, $trackedPropertyTable): void {
                    $globalQuery
                        ->whereNull($trackedPropertyTable . '.' . $trackedPropertyOwnerColumns->ownerTypeColumn)
                        ->whereNull($trackedPropertyTable . '.' . $trackedPropertyOwnerColumns->ownerIdColumn)
                        ->whereNull($experimentTable . '.' . $experimentOwnerColumns->ownerTypeColumn)
                        ->whereNull($experimentTable . '.' . $experimentOwnerColumns->ownerIdColumn);
                });
        });
    }
}
