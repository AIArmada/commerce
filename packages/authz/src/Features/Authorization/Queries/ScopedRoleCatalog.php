<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Queries;

use AIArmada\Authz\Features\Authorization\Authz;
use AIArmada\Authz\Features\Authorization\Models\AuthzScope;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\PermissionRegistrar;

final readonly class ScopedRoleCatalog
{
    public function __construct(
        private Authz $authz,
        private PermissionRegistrar $registrar,
    ) {}

    /** @return list<string> */
    public function roleNamesFor(RecordReference $actor, RecordReference $scopeable): array
    {
        if (! $this->registrar->teams) {
            return [];
        }

        $scope = AuthzScope::query()
            ->where('scopeable_type', $scopeable->type)
            ->where('scopeable_id', $scopeable->id)
            ->first();

        if ($scope === null) {
            return [];
        }

        $model = EloquentRecordReference::resolve($actor);

        if (! $model instanceof Model || ! $model instanceof Authorizable || $model->getMorphClass() !== $actor->type || ! method_exists($model, 'getRoleNames')) {
            return [];
        }

        return $this->authz->withScope($scope, static fn (): array => array_values($model->getRoleNames()->map(static fn (mixed $name): string => (string) $name)->all()), $model);
    }
}
