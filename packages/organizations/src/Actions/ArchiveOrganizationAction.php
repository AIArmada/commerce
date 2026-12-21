<?php

declare(strict_types=1);

namespace AIArmada\Organizations\Actions;

use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\Organizations\Authorization\OrganizationAuthorization;
use AIArmada\Organizations\Enums\OrganizationStatus;
use AIArmada\Organizations\Extensions\OrganizationLifecycleHook;
use AIArmada\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class ArchiveOrganizationAction
{
    use AsAction;

    public function __construct(
        private readonly OrganizationAuthorization $authorization,
        private readonly OrganizationLifecycleHook $lifecycleHook,
    ) {}

    public function handle(Organization $organization, Model $actor): Organization
    {
        return $organization->getConnection()->transaction(function () use ($actor, $organization): Organization {
            $locked = $organization->newQuery()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();
            $organization->setRawAttributes($locked->getAttributes(), true)->unsetRelations();
            $this->authorization->authorize($actor, $organization, PermissionKey::forModel(Organization::class, 'changeStatus'));

            $from = $organization->status;

            if ($from !== OrganizationStatus::Archived) {
                $organization->transitionToStatus(
                    OrganizationStatus::Archived,
                    CarbonImmutable::now(),
                );
                if (! $organization->save()) {
                    throw new RuntimeException('Organization save was cancelled.');
                }
                $organization->getConnection()->afterCommit(fn () => $this->lifecycleHook->statusChanged($organization, $from, OrganizationStatus::Archived, $actor));
            }

            return $organization;
        });
    }
}
