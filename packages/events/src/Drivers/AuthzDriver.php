<?php

declare(strict_types=1);

namespace AIArmada\Events\Drivers;

use AIArmada\Events\Contracts\AuthzPort;
use AIArmada\Events\Contracts\EventAuthzDriver;
use AIArmada\Events\Data\EventAssignmentData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Log;

final class AuthzDriver implements EventAuthzDriver
{
    public function __construct(
        private readonly ?AuthzPort $authz = null,
    ) {}

    public function syncAssignment(EventAssignmentData $assignment): void
    {
        $authz = $this->authz;

        if ($authz === null || ! $authz->available()) {
            return;
        }

        $manageable = $this->model($assignment->manageableType, $assignment->manageableId);

        if (! $manageable instanceof Model) {
            return;
        }

        $scopeId = $authz->resolveRecordScope($manageable->getMorphClass(), (string) $manageable->getKey());

        if ($scopeId === null) {
            return;
        }

        $manager = $this->model($assignment->managerType, $assignment->managerId);

        if (! $manager instanceof Model) {
            return;
        }

        $this->assignManagerToScope($authz, $manager, $scopeId, $assignment->role);
    }

    private function assignManagerToScope(AuthzPort $authz, Model $manager, string | int $scopeId, string $roleName): void
    {
        $assigned = $authz->assignExistingRole(
            $manager->getMorphClass(),
            (string) $manager->getKey(),
            $roleName,
            (string) config('authz.guards.0', 'web'),
            $scopeId,
        );

        if (! $assigned) {
            Log::warning('Skipping management assignment authz sync because the role does not exist in the resolved scope.', [
                'role' => $roleName,
                'scope_id' => $scopeId,
                'manager_type' => $manager->getMorphClass(),
                'manager_id' => (string) $manager->getKey(),
            ]);

            return;
        }

        Log::debug('Synced management assignment to authz role.', [
            'role' => $roleName,
            'scope_id' => $scopeId,
            'manager_type' => $manager->getMorphClass(),
            'manager_id' => (string) $manager->getKey(),
        ]);
    }

    private function model(string $type, string $id): ?Model
    {
        $modelClass = Relation::getMorphedModel($type) ?? $type;

        if (! is_a($modelClass, Model::class, true)) {
            return null;
        }

        $model = $modelClass::query()->find($id);

        return $model instanceof Model ? $model : null;
    }
}
