<?php

declare(strict_types=1);

namespace AIArmada\Communications\Platform;

use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final readonly class RecipientSnapshotRowGuard
{
    /** @param  array<string, mixed> $row */
    public function matches(Model $recipient, array $row, OwnerScopeConfig $config): bool
    {
        if (! is_string($row['id'] ?? null) || ! Str::isUuid($row['id'])
            || ($row['recipient_type'] ?? null) !== $recipient->getMorphClass()
            || (string) ($row['recipient_id'] ?? '') !== (string) $recipient->getKey()) {
            return false;
        }

        if (! $config->enabled) {
            return ($row[$config->ownerTypeColumn] ?? null) === null && ($row[$config->ownerIdColumn] ?? null) === null;
        }

        $owner = OwnerContext::resolveConfigured($config);
        OwnerContext::assertResolvedOrExplicitGlobal($owner);

        $ownerId = $row[$config->ownerIdColumn] ?? null;

        return ($row[$config->ownerTypeColumn] ?? null) === $owner?->getMorphClass()
            && ($owner === null ? $ownerId === null : (is_string($ownerId) || is_int($ownerId)) && (string) $ownerId === (string) $owner->getKey());
    }
}
