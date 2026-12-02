<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use AIArmada\Authz\Features\Authorization\Models\AuthzScope;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

final readonly class UpdateScopeLabel
{
    public function execute(Model $scopeable, ?string $label): void
    {
        $scope = AuthzScope::query()
            ->where('scopeable_type', $scopeable->getMorphClass())
            ->where('scopeable_id', $scopeable->getKey())
            ->first();

        if ($scope !== null && $scope->label !== $label) {
            if (! $scope->forceFill(['label' => $label])->save()) {
                throw new RuntimeException('Authorization scope label update was rejected.');
            }
        }
    }
}
