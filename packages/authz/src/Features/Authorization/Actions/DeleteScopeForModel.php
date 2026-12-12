<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\Authz\Features\Authorization\Models\AuthzScope;
use Illuminate\Database\Eloquent\Model;
use LogicException;

final readonly class DeleteScopeForModel
{
    public function __construct(private DeleteAuthzScope $deleteScope) {}

    public function execute(Model $scopeable): void
    {
        if ($scopeable->getKey() === null || $scopeable->newQueryWithoutScopes()->whereKey($scopeable->getKey())->exists()) {
            throw new LogicException('Authorization scope cleanup requires a deleted scopeable record.');
        }

        if ($scopeable->getConnection() !== (new AuthzScope)->getConnection()) {
            throw new LogicException('Authorization scope cleanup requires a shared database connection.');
        }

        $scope = AuthzScope::query()
            ->where('scopeable_type', $scopeable->getMorphClass())
            ->where('scopeable_id', $scopeable->getKey())
            ->first();

        if ($scope !== null) {
            $this->deleteScope->execute((string) $scope->getKey());
        }
    }
}
