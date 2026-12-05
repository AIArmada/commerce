<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\RecipientRouting\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final readonly class RecipientSnapshotRowGuard
{
    /** @param array<string, mixed> $row */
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

        return ($row[$config->ownerTypeColumn] ?? null) === $owner?->getMorphClass()
            && ($row[$config->ownerIdColumn] ?? null) === $owner?->getKey();
    }
}
