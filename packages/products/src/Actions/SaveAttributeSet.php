<?php

declare(strict_types=1);

namespace AIArmada\Products\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Products\Models\AttributeSet;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class SaveAttributeSet
{
    public function __construct(private SetDefaultAttributeSet $setDefault) {}

    /** @param array<string, mixed> $attributes */
    public function create(array $attributes): AttributeSet
    {
        return DB::transaction(function () use ($attributes): AttributeSet {
            $data = Arr::except($attributes, ['id', 'owner_type', 'owner_id', 'setAttributes', 'groups']);

            if (OwnerScopeConfigFactory::fromConfig('products.owner')->enabled) {
                $owner = OwnerContext::resolve();
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
                $data['owner_type'] = $owner?->getMorphClass();
                $data['owner_id'] = $owner?->getKey();
            }

            $makeDefault = (bool) ($data['is_default'] ?? false);
            $data['is_default'] = false;

            $created = AttributeSet::query()->create($data);

            if (! $created->exists) {
                throw new RuntimeException('Catalog record creation was cancelled.');
            }

            if ($makeDefault) {
                $this->setDefault->execute($created);
                $created->refresh();
            }

            return $created;
        }, 3);
    }

    /** @param array<string, mixed> $attributes */
    public function update(AttributeSet $record, array $attributes): AttributeSet
    {
        return DB::transaction(function () use ($record, $attributes): AttributeSet {
            $query = AttributeSet::query();

            if (OwnerScopeConfigFactory::fromConfig('products.owner')->enabled) {
                $owner = OwnerContext::resolve();
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
                $query->forOwner($owner, false);
            }

            $data = Arr::except($attributes, ['id', 'owner_type', 'owner_id', 'setAttributes', 'groups']);

            if ((bool) ($data['is_default'] ?? false)) {
                $this->setDefault->execute($record);
                unset($data['is_default']);
            }

            $locked = $query->whereKey($record->getKey())->lockForUpdate()->firstOrFail();
            if (! $locked->update($data)) {
                throw new RuntimeException('Catalog record update was cancelled.');
            }

            return $locked;
        }, 3);
    }
}
