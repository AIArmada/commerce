<?php

declare(strict_types=1);

namespace AIArmada\Products\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Products\Models\AttributeGroup;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class SaveAttributeGroup
{
    /** @param array<string, mixed> $attributes */
    public function create(array $attributes): AttributeGroup
    {
        return DB::transaction(function () use ($attributes): AttributeGroup {
            $data = Arr::except($attributes, ['id', 'owner_type', 'owner_id', 'attributes']);

            if (OwnerScopeConfigFactory::fromConfig('products.owner')->enabled) {
                $owner = OwnerContext::resolve();
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
                $data['owner_type'] = $owner?->getMorphClass();
                $data['owner_id'] = $owner?->getKey();
            }

            $created = AttributeGroup::query()->create($data);

            if (! $created->exists) {
                throw new RuntimeException('Catalog record creation was cancelled.');
            }

            return $created;
        });
    }

    /** @param array<string, mixed> $attributes */
    public function update(AttributeGroup $record, array $attributes): AttributeGroup
    {
        return DB::transaction(function () use ($record, $attributes): AttributeGroup {
            $query = AttributeGroup::query();

            if (OwnerScopeConfigFactory::fromConfig('products.owner')->enabled) {
                $owner = OwnerContext::resolve();
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
                $query->forOwner($owner, false);
            }

            $locked = $query->whereKey($record->getKey())->lockForUpdate()->firstOrFail();
            $data = Arr::except($attributes, ['id', 'owner_type', 'owner_id', 'attributes']);
            if (! $locked->update($data)) {
                throw new RuntimeException('Catalog record update was cancelled.');
            }

            return $locked;
        }, 3);
    }
}
