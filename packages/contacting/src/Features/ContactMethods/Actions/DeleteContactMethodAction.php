<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Features\ContactMethods\Actions;

use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;

final readonly class DeleteContactMethodAction
{
    public function execute(ContactMethod $record): bool
    {
        return $record->getConnection()->transaction(function () use ($record): bool {
            $locked = ContactMethod::ownerScopeConfig()->enabled
                ? OwnerWriteGuard::findOrFailForOwner(ContactMethod::class, $record->getKey(), lockForUpdate: true)
                : ContactMethod::query()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

            return (bool) $locked->delete();
        });
    }
}
