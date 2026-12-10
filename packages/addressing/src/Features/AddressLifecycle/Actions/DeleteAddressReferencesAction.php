<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\AddressLifecycle\Actions;

use AIArmada\Addressing\Features\AddressLifecycle\Api\AddressDeletionCleanup;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Addressable;
use AIArmada\Addressing\Features\AddressLifecycle\Models\AddressSnapshot;
use AIArmada\Addressing\Features\AddressLifecycle\Support\AddressOwnerGuard;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class DeleteAddressReferencesAction implements AddressDeletionCleanup
{
    public function execute(string $addressId): void
    {
        (new Address)->getConnection()->transaction(function () use ($addressId): void {
            $address = AddressOwnerGuard::lockAddressForWrite($addressId);

            foreach ($address->areaAssignments()->get() as $assignment) {
                if (! $assignment->delete()) {
                    throw new RuntimeException('An address area assignment could not be removed.');
                }
            }

            $linkIds = $address->addressableLinks()->forOwner()->pluck('id')->all();

            if ($this->deleteLinksById($linkIds) !== count($linkIds)) {
                throw new RuntimeException('An address attachment could not be removed.');
            }

            AddressSnapshot::query()->forOwner()->where('address_id', $addressId)->update(['address_id' => null]);
        });
    }

    /** @param array<mixed> $linkIds */
    private function deleteLinksById(array $linkIds): int
    {
        $config = Addressable::ownerScopeConfig();

        if (! $config->enabled) {
            return DB::table('addressables')->whereIn('id', $linkIds)->delete();
        }

        $owner = OwnerContext::resolveConfigured($config);
        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            sprintf('%s requires an owner context or explicit global context.', Addressable::class),
        );

        if ($owner === null) {
            return DB::table('addressables')
                ->whereIn('id', $linkIds)
                ->whereNull($config->ownerTypeColumn)
                ->whereNull($config->ownerIdColumn)
                ->delete();
        }

        return DB::table('addressables')
            ->whereIn('id', $linkIds)
            ->where($config->ownerTypeColumn, $owner->getMorphClass())
            ->where($config->ownerIdColumn, $owner->getKey())
            ->delete();
    }
}
