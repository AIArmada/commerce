<?php

declare(strict_types=1);

namespace AIArmada\Organizations\Actions;

use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Support\MembershipUserModel;
use AIArmada\Organizations\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class AssertOrganizationAccountCanBeDeletedAction
{
    public function handle(Model $account): void
    {
        MembershipUserModel::assertPersisted($account);

        $organization = new Organization;
        $connection = $account->getConnection();

        if ($organization->getConnection() !== $connection) {
            throw new InvalidArgumentException('Organization account deletion requires a shared database connection.');
        }

        $connection->transaction(function () use ($account, $organization, $connection): void {
            $account->newQuery()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();

            $memberships = $connection->table($organization->membersTable())
                ->where('user_id', $account->getKey());

            if ((clone $memberships)->where('role', MemberRole::Owner->spatieRoleName())->exists()) {
                throw new AuthorizationException('Transfer organization ownership before deleting the account.');
            }

            if ($memberships->exists()) {
                throw new AuthorizationException('Remove organization memberships before deleting the account.');
            }
        });
    }
}
