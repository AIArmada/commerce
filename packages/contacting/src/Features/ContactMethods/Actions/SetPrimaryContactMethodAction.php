<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Features\ContactMethods\Actions;

use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;
use RuntimeException;

final readonly class SetPrimaryContactMethodAction
{
    public function __construct(private SynchronizePrimaryContactMethodAction $synchronize) {}

    public function execute(ContactMethod $contactMethod): ContactMethod
    {
        return $contactMethod->getConnection()->transaction(function () use ($contactMethod): ContactMethod {
            $ownerEnabled = ContactMethod::ownerScopeConfig()->enabled;
            $contactMethod = $ownerEnabled
                ? OwnerWriteGuard::findOrFailForOwner(ContactMethod::class, $contactMethod->getKey())
                : ContactMethod::query()->whereKey($contactMethod->getKey())->firstOrFail();

            $parent = $contactMethod->contactable()->lockForUpdate()->firstOrFail();
            $contactMethod = $ownerEnabled
                ? OwnerWriteGuard::findOrFailForOwner(ContactMethod::class, $contactMethod->getKey(), lockForUpdate: true)
                : ContactMethod::query()->whereKey($contactMethod->getKey())->lockForUpdate()->firstOrFail();

            if ((string) $contactMethod->contactable_id !== (string) $parent->getKey()
                || $contactMethod->contactable_type !== $parent->getMorphClass()) {
                throw new RuntimeException('The contact method parent changed while locking.');
            }

            $contactMethod->is_primary = true;
            if (! $this->synchronize->execute($contactMethod)) {
                throw new RuntimeException('The contact write was cancelled.');
            }

            return $contactMethod->refresh();
        }, attempts: 3);
    }
}
