<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\AddressLifecycle\Actions;

use AIArmada\Addressing\Contracts\AddressAttachmentWriter;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Addressable;
use AIArmada\Addressing\Features\AddressLifecycle\Support\AddressOwnerGuard;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfig;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

final readonly class UpdateAddressAttachmentAction implements AddressAttachmentWriter
{
    /** @param array{type: string, label?: string|null, is_primary: bool} $data */
    public function execute(string $pivotId, array $data): string
    {
        return (new Addressable)->getConnection()->transaction(function () use ($pivotId, $data): string {
            $candidate = $this->writablePivots()->whereKey($pivotId)->firstOrFail();
            $this->lockAddressable($candidate->address_id, $candidate->addressable_type, $candidate->addressable_id);

            $current = $this->writablePivots()->whereKey($pivotId)->lockForUpdate()->firstOrFail();

            if ($current->address_id !== $candidate->address_id
                || $current->addressable_type !== $candidate->addressable_type
                || (string) $current->addressable_id !== (string) $candidate->addressable_id) {
                throw new RuntimeException('The address attachment changed while it was being updated.');
            }

            $type = mb_trim($data['type']);

            if ($type === '') {
                throw ValidationException::withMessages(['type' => 'An attachment type is required.']);
            }

            $collision = $this->writablePivots()
                ->where('addressable_type', $current->addressable_type)
                ->where('addressable_id', $current->addressable_id)
                ->where('address_id', $current->address_id)
                ->where('type', $type)
                ->whereKeyNot($current->getKey())
                ->exists();

            if ($collision) {
                throw ValidationException::withMessages(['type' => 'This address is already attached with that type.']);
            }

            if ($data['is_primary']) {
                $this->demoteLinks($current->addressable_type, $current->addressable_id, $type, (string) $current->getKey());
            }

            $updates = [
                'type' => $type,
                'is_primary' => $data['is_primary'],
            ];

            if (array_key_exists('label', $data)) {
                $updates['label'] = $data['label'];
            }

            $this->updateLinkById($current->getKey(), $updates);

            return (string) $current->getKey();
        });
    }

    public function detach(string $pivotId): void
    {
        (new Addressable)->getConnection()->transaction(function () use ($pivotId): void {
            $candidate = $this->writablePivots()->whereKey($pivotId)->firstOrFail();
            $this->lockAddressable($candidate->address_id, $candidate->addressable_type, $candidate->addressable_id);

            $current = $this->writablePivots()->whereKey($pivotId)->lockForUpdate()->firstOrFail();

            if ($current->address_id !== $candidate->address_id
                || $current->addressable_type !== $candidate->addressable_type
                || (string) $current->addressable_id !== (string) $candidate->addressable_id) {
                throw new RuntimeException('The address attachment changed while it was being removed.');
            }

            if ($this->deleteLinkById($current->getKey()) !== 1) {
                throw new RuntimeException('The address attachment could not be removed.');
            }
        });
    }

    public function detachAll(string $addressableType, string $addressableId): void
    {
        (new Addressable)->getConnection()->transaction(function () use ($addressableType, $addressableId): void {
            AddressOwnerGuard::lockAddressableForWrite($addressableType, $addressableId);

            $pivots = $this->writablePivots()
                ->where('addressable_type', $addressableType)
                ->where('addressable_id', $addressableId)
                ->lockForUpdate()
                ->get();

            if ($this->deleteSubjectLinks($addressableType, $addressableId) !== $pivots->count()) {
                throw new RuntimeException('An address attachment could not be removed.');
            }
        });
    }

    public function attach(string $addressId, string $addressableType, string $addressableId, string $type = 'primary', bool $isPrimary = false, ?string $label = null): string
    {
        return (new Addressable)->getConnection()->transaction(function () use ($addressId, $addressableType, $addressableId, $type, $isPrimary, $label): string {
            $this->lockAddressable($addressId, $addressableType, $addressableId);
            $type = mb_trim($type);

            if ($type === '') {
                throw ValidationException::withMessages(['type' => 'An attachment type is required.']);
            }

            $existing = $this->writablePivots()
                ->where('address_id', $addressId)
                ->where('addressable_type', $addressableType)
                ->where('addressable_id', $addressableId)
                ->where('type', $type)
                ->lockForUpdate()
                ->first();

            if ($isPrimary) {
                $this->demotePrimary($addressableType, $addressableId, $type, $existing?->getKey());
            }

            if ($existing instanceof Addressable) {
                $updates = [];

                if ($isPrimary) {
                    $updates['is_primary'] = true;
                }

                if ($label !== null && $existing->label !== $label) {
                    $updates['label'] = $label;
                }

                if ($updates !== []) {
                    $this->updateLinkById($existing->getKey(), $updates);
                }

                return (string) $existing->getKey();
            }

            $pivotId = (string) Str::orderedUuid();
            $attributes = [
                'id' => $pivotId,
                'address_id' => $addressId,
                'addressable_type' => $addressableType,
                'addressable_id' => $addressableId,
                'type' => $type,
                'is_primary' => $isPrimary,
                'label' => $label,
                'created_at' => CarbonImmutable::now()->toDateTimeString(),
                'updated_at' => CarbonImmutable::now()->toDateTimeString(),
            ];

            $config = Addressable::ownerScopeConfig();

            if ($config->enabled) {
                $owner = OwnerContext::resolveConfigured($config);

                if ($owner === null) {
                    OwnerContext::assertResolvedOrExplicitGlobal(
                        $owner,
                        sprintf('%s requires an owner context before creating records. Use OwnerContext::withOwner(null, ...) for explicit global records.', Addressable::class),
                    );
                } elseif ($config->autoAssignOnCreate) {
                    $attributes[$config->ownerTypeColumn] = $owner->getMorphClass();
                    $attributes[$config->ownerIdColumn] = $owner->getKey();
                }
            }

            if (! DB::table('addressables')->insert($attributes)) {
                throw new RuntimeException('The address attachment could not be created.');
            }

            return $pivotId;
        });
    }

    public function setPrimary(string $addressId, string $addressableType, string $addressableId, string $type = 'primary'): string
    {
        return (new Addressable)->getConnection()->transaction(function () use ($addressId, $addressableType, $addressableId, $type): string {
            $this->lockAddressable($addressId, $addressableType, $addressableId);
            $type = mb_trim($type);

            if ($type === '') {
                throw ValidationException::withMessages(['type' => 'An attachment type is required.']);
            }

            $pivot = $this->writablePivots()
                ->where('address_id', $addressId)
                ->where('addressable_type', $addressableType)
                ->where('addressable_id', $addressableId)
                ->where('type', $type)
                ->lockForUpdate()
                ->first();

            if (! $pivot instanceof Addressable) {
                throw new InvalidArgumentException('The address must be attached with the requested type before it can be primary.');
            }

            $this->demotePrimary($addressableType, $addressableId, $type, (string) $pivot->getKey());

            if ($this->updateLinkById($pivot->getKey(), ['is_primary' => true]) !== 1) {
                throw new RuntimeException('The primary address attachment could not be updated.');
            }

            return (string) $pivot->getKey();
        });
    }

    private function lockAddressable(string $addressId, string $addressableType, string $addressableId): void
    {
        AddressOwnerGuard::lockAddressableForWrite($addressableType, $addressableId);
        AddressOwnerGuard::lockAddressForWrite($addressId);
    }

    /** @return Builder<Addressable> */
    private function writablePivots(): Builder
    {
        return Addressable::query()->forOwner()
            ->whereHas('address', static fn ($query) => $query->forOwner());
    }

    private function demotePrimary(string $addressableType, string $addressableId, string $type, ?string $exceptId = null): void
    {
        $this->demoteLinks($addressableType, $addressableId, $type, $exceptId);
    }

    private function demoteLinks(string $addressableType, string $addressableId, string $type, ?string $exceptId): void
    {
        $config = Addressable::ownerScopeConfig();

        if (! $config->enabled) {
            DB::table('addressables')
                ->where('addressable_type', $addressableType)
                ->where('addressable_id', $addressableId)
                ->where('type', $type)
                ->where('is_primary', true)
                ->where('id', '!=', $exceptId ?? '')
                ->update(['is_primary' => false, 'updated_at' => CarbonImmutable::now()->toDateTimeString()]);

            return;
        }

        $owner = $this->resolveLinkOwner($config);

        if ($owner === null) {
            DB::table('addressables')
                ->where('addressable_type', $addressableType)
                ->where('addressable_id', $addressableId)
                ->where('type', $type)
                ->where('is_primary', true)
                ->where('id', '!=', $exceptId ?? '')
                ->whereNull($config->ownerTypeColumn)
                ->whereNull($config->ownerIdColumn)
                ->whereExists(fn (QueryBuilder $exists): QueryBuilder => $this->addressOwnerExists($exists, null))
                ->update(['is_primary' => false, 'updated_at' => CarbonImmutable::now()->toDateTimeString()]);

            return;
        }

        DB::table('addressables')
            ->where('addressable_type', $addressableType)
            ->where('addressable_id', $addressableId)
            ->where('type', $type)
            ->where('is_primary', true)
            ->where('id', '!=', $exceptId ?? '')
            ->where($config->ownerTypeColumn, $owner->getMorphClass())
            ->where($config->ownerIdColumn, $owner->getKey())
            ->whereExists(fn (QueryBuilder $exists): QueryBuilder => $this->addressOwnerExists($exists, $owner))
            ->update(['is_primary' => false, 'updated_at' => CarbonImmutable::now()->toDateTimeString()]);
    }

    /** @param array<string, mixed> $updates */
    private function updateLinkById(mixed $id, array $updates): int
    {
        $updates['updated_at'] = CarbonImmutable::now()->toDateTimeString();
        $config = Addressable::ownerScopeConfig();

        if (! $config->enabled) {
            return DB::table('addressables')->where('id', $id)->update($updates);
        }

        $owner = $this->resolveLinkOwner($config);

        if ($owner === null) {
            return DB::table('addressables')
                ->where('id', $id)
                ->whereNull($config->ownerTypeColumn)
                ->whereNull($config->ownerIdColumn)
                ->update($updates);
        }

        return DB::table('addressables')
            ->where('id', $id)
            ->where($config->ownerTypeColumn, $owner->getMorphClass())
            ->where($config->ownerIdColumn, $owner->getKey())
            ->update($updates);
    }

    private function deleteLinkById(mixed $id): int
    {
        $config = Addressable::ownerScopeConfig();

        if (! $config->enabled) {
            return DB::table('addressables')->where('id', $id)->delete();
        }

        $owner = $this->resolveLinkOwner($config);

        if ($owner === null) {
            return DB::table('addressables')
                ->where('id', $id)
                ->whereNull($config->ownerTypeColumn)
                ->whereNull($config->ownerIdColumn)
                ->delete();
        }

        return DB::table('addressables')
            ->where('id', $id)
            ->where($config->ownerTypeColumn, $owner->getMorphClass())
            ->where($config->ownerIdColumn, $owner->getKey())
            ->delete();
    }

    private function deleteSubjectLinks(string $addressableType, string $addressableId): int
    {
        $config = Addressable::ownerScopeConfig();

        if (! $config->enabled) {
            return DB::table('addressables')
                ->where('addressable_type', $addressableType)
                ->where('addressable_id', $addressableId)
                ->delete();
        }

        $owner = $this->resolveLinkOwner($config);

        if ($owner === null) {
            return DB::table('addressables')
                ->where('addressable_type', $addressableType)
                ->where('addressable_id', $addressableId)
                ->whereNull($config->ownerTypeColumn)
                ->whereNull($config->ownerIdColumn)
                ->whereExists(fn (QueryBuilder $exists): QueryBuilder => $this->addressOwnerExists($exists, null))
                ->delete();
        }

        return DB::table('addressables')
            ->where('addressable_type', $addressableType)
            ->where('addressable_id', $addressableId)
            ->where($config->ownerTypeColumn, $owner->getMorphClass())
            ->where($config->ownerIdColumn, $owner->getKey())
            ->whereExists(fn (QueryBuilder $exists): QueryBuilder => $this->addressOwnerExists($exists, $owner))
            ->delete();
    }

    private function addressOwnerExists(QueryBuilder $exists, ?Model $owner): QueryBuilder
    {
        $addressConfig = Address::ownerScopeConfig();
        $exists->from('addresses')->selectRaw('1')->whereColumn('addresses.id', 'addressables.address_id');

        if ($owner === null) {
            $exists->whereNull('addresses.' . $addressConfig->ownerTypeColumn)
                ->whereNull('addresses.' . $addressConfig->ownerIdColumn);
        } else {
            $exists->where('addresses.' . $addressConfig->ownerTypeColumn, $owner->getMorphClass())
                ->where('addresses.' . $addressConfig->ownerIdColumn, $owner->getKey());
        }

        return $exists;
    }

    private function resolveLinkOwner(OwnerScopeConfig $config): ?Model
    {
        $owner = OwnerContext::resolveConfigured($config);
        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            sprintf('%s requires an owner context or explicit global context.', Addressable::class),
        );

        return $owner;
    }
}
