<?php

declare(strict_types=1);

namespace AIArmada\Events\Traits;

use AIArmada\Addressing\Contracts\AddressAttachmentWriter;
use AIArmada\Addressing\Features\AddressLifecycle\Api\AddressAdminApi;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use LogicException;

/**
 * @phpstan-type AddressOwnerScopeConfig array{enabled: bool, includeGlobal: bool, ownerTypeColumn: string, ownerIdColumn: string}
 */
trait HasAddresses
{
    /** @return MorphMany<Model, $this> */
    public function addressAttachments(): MorphMany
    {
        return $this->morphMany(ModelClassGuard::assertModelClass(app(AddressAdminApi::class)->addressableModelClass()), 'addressable')
            ->whereHas('address');
    }

    /**
     * @return MorphToMany<Model, $this>
     */
    public function addresses(): MorphToMany
    {
        $pivotTable = 'addressables';

        $relation = $this->morphToMany(
            ModelClassGuard::assertModelClass(app(AddressAdminApi::class)->addressModelClass()),
            'addressable',
            'addressables',
        )
            ->using($this->addressablePivotClass())
            ->withPivot(['id', 'type', 'label', 'is_primary', 'valid_from', 'valid_until', 'owner_type', 'owner_id'])
            ->withTimestamps()
            ->orderBy("{$pivotTable}.is_primary", 'desc')
            ->orderBy("{$pivotTable}.created_at", 'desc');

        return $this->applyAddressOwnerScope($relation);
    }

    public function primaryAddress(?string $type = null): ?Model
    {
        if ($this->relationLoaded('addresses')) {
            $cached = $this->primaryFromLoadedAddresses($type);

            if ($cached instanceof Model) {
                return $cached;
            }
        }

        $pivotTable = 'addressables';
        $query = $this->validAddressQuery(
            $this->addresses()->where("{$pivotTable}.is_primary", true),
        );

        if ($type !== null) {
            $query->where("{$pivotTable}.type", $type);
        }

        return $query->first();
    }

    private function primaryFromLoadedAddresses(?string $type): ?Model
    {
        /** @var Collection<int, Model> $addresses */
        $addresses = $this->authorizeLoadedAddresses($this->getRelation('addresses'));
        $now = CarbonImmutable::now();

        return $addresses->first(function (Model $address) use ($type, $now): bool {
            $pivot = $address->getRelationValue('pivot');

            return $pivot instanceof Model
                && (bool) $pivot->getAttribute('is_primary')
                && ($type === null || $pivot->getAttribute('type') === $type)
                && ($pivot->getAttribute('valid_from') === null || $pivot->getAttribute('valid_from') <= $now)
                && ($pivot->getAttribute('valid_until') === null || $pivot->getAttribute('valid_until') >= $now);
        });
    }

    /**
     * @param  Collection<int, Model>  $addresses
     * @return Collection<int, Model>
     */
    private function authorizeLoadedAddresses(Collection $addresses): Collection
    {
        $addressClass = app(AddressAdminApi::class)->addressModelClass();
        $config = app(AddressAdminApi::class)->addressOwnerScopeConfig();

        if (! $config['enabled']) {
            return $addresses;
        }

        $owner = OwnerContext::resolve();

        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            sprintf('%s requires an owner context or explicit global context.', $addressClass),
        );

        $includeGlobal = OwnerScopeOverride::suppressIncludeGlobal() ? false : $config['includeGlobal'];
        $pivotConfig = app(AddressAdminApi::class)->addressableOwnerScopeConfig();
        $pivotIncludeGlobal = OwnerScopeOverride::suppressIncludeGlobal() ? false : $pivotConfig['includeGlobal'];

        foreach ($addresses as $address) {
            if ($this->trustedOwnerTuple($address, $config) === null) {
                return new Collection;
            }

            if (! $pivotConfig['enabled']) {
                continue;
            }

            $pivot = $address->getRelationValue('pivot');

            if (! $pivot instanceof Model || $this->trustedOwnerTuple($pivot, $pivotConfig) === null) {
                return new Collection;
            }
        }

        return $addresses->filter(fn (Model $address): bool => $this->loadedRowIsVisible(
            $address,
            $owner,
            $includeGlobal,
            $config,
            $pivotIncludeGlobal,
            $pivotConfig,
        ));
    }

    /**
     * @param  AddressOwnerScopeConfig  $config
     * @param  AddressOwnerScopeConfig  $pivotConfig
     */
    private function loadedRowIsVisible(
        Model $address,
        ?Model $owner,
        bool $includeGlobal,
        array $config,
        bool $pivotIncludeGlobal,
        array $pivotConfig,
    ): bool {
        $addressTuple = $this->trustedOwnerTuple($address, $config);

        if ($addressTuple === null || ! $this->tupleIsVisible($addressTuple, $owner, $includeGlobal)) {
            return false;
        }

        if (! $pivotConfig['enabled']) {
            return true;
        }

        $pivot = $address->getRelationValue('pivot');

        if (! $pivot instanceof Model) {
            return false;
        }

        $pivotTuple = $this->trustedOwnerTuple($pivot, $pivotConfig);

        return $pivotTuple !== null && $this->tupleIsVisible($pivotTuple, $owner, $pivotIncludeGlobal);
    }

    /**
     * @param  AddressOwnerScopeConfig  $config
     * @return array{0: mixed, 1: mixed}|null
     */
    private function trustedOwnerTuple(Model $model, array $config): ?array
    {
        $typeColumn = $config['ownerTypeColumn'];
        $idColumn = $config['ownerIdColumn'];
        $original = $model->getOriginal();

        if (is_array($original)
            && array_key_exists($typeColumn, $original)
            && array_key_exists($idColumn, $original)) {
            return [$original[$typeColumn], $original[$idColumn]];
        }

        $attributes = $model->getAttributes();

        if (array_key_exists($typeColumn, $attributes) && array_key_exists($idColumn, $attributes)) {
            return [$attributes[$typeColumn], $attributes[$idColumn]];
        }

        return null;
    }

    /**
     * @param  array{0: mixed, 1: mixed}  $tuple
     */
    private function tupleIsVisible(array $tuple, ?Model $owner, bool $includeGlobal): bool
    {
        [$type, $id] = $tuple;
        $isGlobal = $type === null && $id === null;

        if ($owner === null) {
            return $isGlobal;
        }

        if ($isGlobal) {
            return $includeGlobal;
        }

        return $type === $owner->getMorphClass() && (string) $id === (string) $owner->getKey();
    }

    /**
     * @return Collection<int, Model>
     */
    public function addressesOfType(string $type): Collection
    {
        /** @var Collection<int, Model> */
        return $this->validAddressQuery(
            $this->addresses()->where(
                'addressables' . '.type',
                $type,
            ),
        )->get();
    }

    public function attachAddress(
        Model $address,
        string $type = 'primary',
        bool $isPrimary = false,
        ?string $label = null,
    ): Model {
        $id = app(AddressAttachmentWriter::class)->attach(
            (string) $address->getKey(),
            $this->getMorphClass(),
            (string) $this->getKey(),
            $type,
            $isPrimary,
            $label,
        );

        $this->unsetRelation('addresses');
        $this->unsetRelation('addressAttachments');

        $addressableClass = ModelClassGuard::assertModelClass(app(AddressAdminApi::class)->addressableModelClass());

        return $addressableClass::query()->findOrFail($id);
    }

    public function setPrimaryAddress(Model $address, string $type = 'primary'): Model
    {
        $id = app(AddressAttachmentWriter::class)->setPrimary(
            (string) $address->getKey(),
            $this->getMorphClass(),
            (string) $this->getKey(),
            $type,
        );

        $this->unsetRelation('addresses');
        $this->unsetRelation('addressAttachments');

        $addressableClass = ModelClassGuard::assertModelClass(app(AddressAdminApi::class)->addressableModelClass());

        return $addressableClass::query()->findOrFail($id);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeWithPrimaryAddress(Builder $query, ?string $type = null): void
    {
        $query->with(['addresses' => function (MorphToMany $q) use ($type): void {
            $pivotTable = 'addressables';
            $this->validAddressQuery(
                $q->where("{$pivotTable}.is_primary", true),
            );

            if ($type !== null) {
                $q->where("{$pivotTable}.type", $type);
            }
        }]);
    }

    /**
     * @template TQuery of Builder<Model>|MorphToMany<Model, *>
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    private function validAddressQuery(Builder | MorphToMany $query): Builder | MorphToMany
    {
        $now = CarbonImmutable::now();

        $query
            ->where(function (Builder $q) use ($now): void {
                $pivotTable = 'addressables';
                $q->whereNull("{$pivotTable}.valid_from")
                    ->orWhere("{$pivotTable}.valid_from", '<=', $now);
            })
            ->where(function (Builder $q) use ($now): void {
                $pivotTable = 'addressables';
                $q->whereNull("{$pivotTable}.valid_until")
                    ->orWhere("{$pivotTable}.valid_until", '>=', $now);
            });

        return $query;
    }

    /** @return class-string<MorphPivot> */
    private function addressablePivotClass(): string
    {
        $class = app(AddressAdminApi::class)->addressableModelClass();

        if (! is_a($class, MorphPivot::class, true)) {
            throw new LogicException('The address Api must return an Eloquent pivot model class.');
        }

        return $class;
    }

    private function applyAddressOwnerScope(MorphToMany $relation): MorphToMany
    {
        $config = app(AddressAdminApi::class)->addressableOwnerScopeConfig();

        if (! $config['enabled']) {
            return $relation;
        }

        $owner = OwnerContext::resolve();

        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            sprintf('%s requires an owner context or explicit global context.', app(AddressAdminApi::class)->addressModelClass()),
        );

        $ownerTypeColumn = $relation->getTable() . '.' . $config['ownerTypeColumn'];
        $ownerIdColumn = $relation->getTable() . '.' . $config['ownerIdColumn'];
        $includeGlobal = OwnerScopeOverride::suppressIncludeGlobal() ? false : $config['includeGlobal'];

        if ($owner === null) {
            $relation->whereNull($ownerTypeColumn);
            $relation->whereNull($ownerIdColumn);
        } else {
            $relation->where(function (Builder $query) use ($owner, $includeGlobal, $ownerTypeColumn, $ownerIdColumn): void {
                $query->where($ownerTypeColumn, $owner->getMorphClass())
                    ->where($ownerIdColumn, $owner->getKey());

                if ($includeGlobal) {
                    $query->orWhere(function (Builder $inner) use ($ownerTypeColumn, $ownerIdColumn): void {
                        $inner->whereNull($ownerTypeColumn)->whereNull($ownerIdColumn);
                    });
                }
            });
        }

        return $relation;
    }
}
