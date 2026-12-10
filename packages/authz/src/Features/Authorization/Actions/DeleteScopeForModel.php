<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\Authz\Features\Authorization\Api\ScopeDeletion;
use AIArmada\Authz\Features\Authorization\Models\AuthzScope;

final readonly class DeleteScopeForModel implements ScopeDeletion
{
    public function __construct(private DeleteAuthzScope $deleteScope) {}

    public function deleteForScopeable(string $scopeableType, string $scopeableId): void
    {
        $scope = AuthzScope::query()
            ->where('scopeable_type', $scopeableType)
            ->where('scopeable_id', $scopeableId)
            ->first();

        if ($scope !== null) {
            $this->deleteScope->execute((string) $scope->getKey());
        }
    }
}
