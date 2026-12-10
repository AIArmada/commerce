<?php

declare(strict_types=1);

namespace AIArmada\Growth\Queries;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleColumns;
use AIArmada\Growth\Api\TrackedPropertyAccess;
use AIArmada\Growth\Api\TrackedPropertySummary;
use AIArmada\Growth\Models\Experiment;
use AIArmada\Signals\Features\Ingestion\Api\IngestionApi;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final readonly class EloquentTrackedPropertyAccess implements TrackedPropertyAccess
{
    public function __construct(private IngestionApi $ingestionApi) {}

    public function trackedPropertyOwnerScopingEnabled(): bool
    {
        return $this->ingestionApi->trackedPropertyOwnerScopingEnabled();
    }

    public function hasWritableTrackedProperty(): bool
    {
        return $this->ingestionApi->hasWritableTrackedProperty();
    }

    public function trackedPropertyOwnerTypeColumn(): string
    {
        return $this->ingestionApi->trackedPropertyOwnerTypeColumn();
    }

    public function trackedPropertyOwnerIdColumn(): string
    {
        return $this->ingestionApi->trackedPropertyOwnerIdColumn();
    }

    public function trackedPropertySummaryForExperimentOwner(
        string | int | null $trackedPropertyId,
        string | int | null $experimentOwnerType,
        string | int | null $experimentOwnerId,
        bool $experimentOwnerScopingEnabled,
        bool $experimentOwnerAccessible,
    ): ?TrackedPropertySummary {
        $attributes = $this->ingestionApi->trackedPropertyAttributesForExperimentOwner(
            trackedPropertyId: $trackedPropertyId,
            experimentOwnerType: $experimentOwnerType,
            experimentOwnerId: $experimentOwnerId,
            experimentOwnerScopingEnabled: $experimentOwnerScopingEnabled,
            experimentOwnerAccessible: $experimentOwnerAccessible,
        );

        if ($attributes === null) {
            return null;
        }

        $id = $attributes['id'] ?? $trackedPropertyId;
        $name = $attributes['name'] ?? '';
        $currency = $attributes['currency'] ?? '';

        return new TrackedPropertySummary(
            is_scalar($id) ? (string) $id : '',
            is_scalar($name) ? (string) $name : '',
            is_scalar($currency) ? (string) $currency : '',
        );
    }

    public function trackedPropertyNameForExperimentOwner(
        string | int | null $trackedPropertyId,
        string | int | null $experimentOwnerType,
        string | int | null $experimentOwnerId,
        bool $experimentOwnerScopingEnabled,
        bool $experimentOwnerAccessible,
    ): ?string {
        return $this->ingestionApi->trackedPropertyNameForExperimentOwner(
            trackedPropertyId: $trackedPropertyId,
            experimentOwnerType: $experimentOwnerType,
            experimentOwnerId: $experimentOwnerId,
            experimentOwnerScopingEnabled: $experimentOwnerScopingEnabled,
            experimentOwnerAccessible: $experimentOwnerAccessible,
        );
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
        $trackedPropertyTable = $this->ingestionApi->trackedPropertyTable();

        /** @var class-string<Model> $trackedPropertyModelClass */
        $trackedPropertyModelClass = $this->ingestionApi->trackedPropertyModelClass();

        $trackedPropertyQuery = $trackedPropertyModelClass::query();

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
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    private function scopeTrackedPropertyQueryToExperimentOwner(
        Builder $query,
        string $trackedPropertyTable,
        string $experimentTable,
    ): Builder {
        $experimentOwnerColumns = OwnerTupleColumns::forModelClass(Experiment::class);
        $trackedPropertyOwnerTypeColumn = $this->ingestionApi->trackedPropertyOwnerTypeColumn();
        $trackedPropertyOwnerIdColumn = $this->ingestionApi->trackedPropertyOwnerIdColumn();

        return $query->where(function (Builder $query) use ($experimentOwnerColumns, $experimentTable, $trackedPropertyOwnerTypeColumn, $trackedPropertyOwnerIdColumn, $trackedPropertyTable): void {
            $query
                ->where(function (Builder $ownerMatchedQuery) use ($experimentOwnerColumns, $experimentTable, $trackedPropertyOwnerTypeColumn, $trackedPropertyOwnerIdColumn, $trackedPropertyTable): void {
                    $ownerMatchedQuery
                        ->whereColumn(
                            $trackedPropertyTable . '.' . $trackedPropertyOwnerTypeColumn,
                            $experimentTable . '.' . $experimentOwnerColumns->ownerTypeColumn,
                        )
                        ->whereColumn(
                            $trackedPropertyTable . '.' . $trackedPropertyOwnerIdColumn,
                            $experimentTable . '.' . $experimentOwnerColumns->ownerIdColumn,
                        );
                })
                ->orWhere(function (Builder $globalQuery) use ($experimentOwnerColumns, $experimentTable, $trackedPropertyOwnerTypeColumn, $trackedPropertyOwnerIdColumn, $trackedPropertyTable): void {
                    $globalQuery
                        ->whereNull($trackedPropertyTable . '.' . $trackedPropertyOwnerTypeColumn)
                        ->whereNull($trackedPropertyTable . '.' . $trackedPropertyOwnerIdColumn)
                        ->whereNull($experimentTable . '.' . $experimentOwnerColumns->ownerTypeColumn)
                        ->whereNull($experimentTable . '.' . $experimentOwnerColumns->ownerIdColumn);
                });
        });
    }
}
