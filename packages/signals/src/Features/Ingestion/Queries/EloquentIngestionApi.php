<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleColumns;
use AIArmada\Signals\Features\Ingestion\Api\IngestionApi;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class EloquentIngestionApi implements IngestionApi
{
    /** @return class-string<Model> */
    public function trackedPropertyModelClass(): string
    {
        return TrackedProperty::class;
    }

    /** @return class-string<Model> */
    public function signalIdentityModelClass(): string
    {
        return SignalIdentity::class;
    }

    /** @return class-string<Model> */
    public function signalSessionModelClass(): string
    {
        return SignalSession::class;
    }

    /** @return class-string<Model> */
    public function signalEventModelClass(): string
    {
        return SignalEvent::class;
    }

    public function trackedPropertyOwnerScopingEnabled(): bool
    {
        return TrackedProperty::ownerScopeConfig()->enabled;
    }

    public function hasWritableTrackedProperty(): bool
    {
        $config = TrackedProperty::ownerScopeConfig();

        if (! $config->enabled) {
            return true;
        }

        $owner = OwnerContext::resolveConfigured($config);

        OwnerContext::assertResolvedOrExplicitGlobal($owner, 'Growth requires an owner context or explicit global context.');

        return OwnerQuery::applyToEloquentBuilder(
            TrackedProperty::query()->withoutGlobalScope(OwnerScope::class),
            $owner,
            false,
            $config->ownerTypeColumn,
            $config->ownerIdColumn,
        )->exists();
    }

    public function trackedPropertyOwnerTypeColumn(): string
    {
        return OwnerTupleColumns::forModelClass(TrackedProperty::class)->ownerTypeColumn;
    }

    public function trackedPropertyOwnerIdColumn(): string
    {
        return OwnerTupleColumns::forModelClass(TrackedProperty::class)->ownerIdColumn;
    }

    public function trackedPropertyTable(): string
    {
        return (new TrackedProperty)->getTable();
    }

    /** @return array<string, mixed>|null */
    public function trackedPropertyAttributesForExperimentOwner(
        string | int | null $trackedPropertyId,
        string | int | null $experimentOwnerType,
        string | int | null $experimentOwnerId,
        bool $experimentOwnerScopingEnabled,
        bool $experimentOwnerAccessible,
    ): ?array {
        $query = $this->trackedPropertyQueryForExperimentOwner(
            $experimentOwnerType,
            $experimentOwnerId,
            $experimentOwnerScopingEnabled,
            $experimentOwnerAccessible,
        );

        if ($query === null) {
            return null;
        }

        $trackedProperty = $query->whereKey($trackedPropertyId)->first();

        return $trackedProperty instanceof TrackedProperty ? $trackedProperty->getAttributes() : null;
    }

    public function trackedPropertyNameForExperimentOwner(
        string | int | null $trackedPropertyId,
        string | int | null $experimentOwnerType,
        string | int | null $experimentOwnerId,
        bool $experimentOwnerScopingEnabled,
        bool $experimentOwnerAccessible,
    ): ?string {
        $query = $this->trackedPropertyQueryForExperimentOwner(
            $experimentOwnerType,
            $experimentOwnerId,
            $experimentOwnerScopingEnabled,
            $experimentOwnerAccessible,
        );

        if ($query === null) {
            return null;
        }

        $name = $query->whereKey($trackedPropertyId)->value('name');

        return is_string($name) ? $name : (is_scalar($name) ? (string) $name : null);
    }

    /**
     * @return Builder<TrackedProperty>|null
     */
    private function trackedPropertyQueryForExperimentOwner(
        string | int | null $experimentOwnerType,
        string | int | null $experimentOwnerId,
        bool $experimentOwnerScopingEnabled,
        bool $experimentOwnerAccessible,
    ): ?Builder {
        if ($experimentOwnerScopingEnabled) {
            if (! $experimentOwnerAccessible) {
                return null;
            }

            $recordOwner = $this->experimentOwnerModel($experimentOwnerType, $experimentOwnerId);

            if ($recordOwner === false) {
                return null;
            }

            $config = TrackedProperty::ownerScopeConfig();

            if (! $config->enabled) {
                return TrackedProperty::query();
            }

            return OwnerQuery::applyToEloquentBuilder(
                TrackedProperty::query()->withoutGlobalScope(OwnerScope::class),
                $recordOwner,
                false,
                $config->ownerTypeColumn,
                $config->ownerIdColumn,
            );
        }

        return OwnerUiScope::apply(TrackedProperty::query());
    }

    private function experimentOwnerModel(string | int | null $ownerType, string | int | null $ownerId): Model | false | null
    {
        if ($ownerType === null && $ownerId === null) {
            return null;
        }

        if (($ownerType === null) !== ($ownerId === null)) {
            return false;
        }

        if (! is_string($ownerType) || $ownerType === '') {
            return false;
        }

        if ((string) $ownerId === '') {
            return false;
        }

        try {
            return OwnerContext::fromTypeAndId($ownerType, $ownerId);
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
