<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Queries;

use AIArmada\CommerceSupport\Features\Webhooks\Models\WebhookRecord;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

trait WebhookOwnerFilter
{
    private function assertReadSelection(string $provider, string $ownerConfigKey, ?string $ownerType, ?string $ownerId): void
    {
        if ($provider === '' || $ownerConfigKey === '' || ($ownerType === null) !== ($ownerId === null)) {
            throw new InvalidArgumentException('A provider, owner config key and complete owner identity are required to read webhook calls.');
        }
    }

    /**
     * @param  Builder<WebhookRecord>  $query
     * @return Builder<WebhookRecord>
     */
    private function applyOwnerFilter(Builder $query, string $ownerConfigKey, ?string $ownerType, ?string $ownerId, bool $includeGlobal): Builder
    {
        $scope = OwnerScopeConfigFactory::fromConfig($ownerConfigKey);

        if (! $scope->enabled && $ownerType === null) {
            return $query;
        }

        if ($ownerType === null) {
            return $query->whereNull('owner_type')->whereNull('owner_id');
        }

        $includeGlobal = $includeGlobal && ! OwnerScopeOverride::suppressIncludeGlobal();

        return $query->where(function (Builder $inner) use ($ownerType, $ownerId, $includeGlobal): void {
            $inner->where('owner_type', $ownerType)->where('owner_id', $ownerId);

            if ($includeGlobal) {
                $inner->orWhere(function (Builder $global): void {
                    $global->whereNull('owner_type')->whereNull('owner_id');
                });
            }
        });
    }
}
