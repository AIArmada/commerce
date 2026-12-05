<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\RecipientRouting\Api;

use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\Communications\Features\RecipientRouting\Queries\RecipientReferenceGuard;
use AIArmada\Communications\Features\RecipientRouting\Queries\RecipientSnapshotRowGuard;
use Illuminate\Database\Eloquent\Model;

final readonly class RecipientLifecycleGuard
{
    public function __construct(
        private RecipientReferenceGuard $recipients,
        private RecipientSnapshotRowGuard $rows,
    ) {}

    public function resolve(Model $recipient, bool $lockForUpdate = false): Model
    {
        return $this->recipients->resolve($recipient, $lockForUpdate);
    }

    /** @param  array<string, mixed>  $row */
    public function matches(Model $recipient, array $row, OwnerScopeConfig $config): bool
    {
        return $this->rows->matches($recipient, $row, $config);
    }
}
