<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\Persistence;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

final readonly class PassDetacher
{
    public function detachFromTicketType(string $ticketTypeId, ?string $ownerType, string | int | null $ownerId): void
    {
        (new Pass)->getConnection()->transaction(function () use ($ticketTypeId, $ownerType, $ownerId): void {
            $scope = Pass::ownerScopeConfig();

            if ($scope->enabled) {
                $owner = OwnerContext::resolveConfigured($scope);
                OwnerContext::assertResolvedOrExplicitGlobal($owner);

                $contextType = $owner?->getMorphClass();
                $contextId = $owner?->getKey();

                if ($ownerType !== $contextType || (string) $ownerId !== (string) $contextId) {
                    throw new AuthorizationException('The ticket type owner does not match the current owner scope.');
                }
            }

            $passes = Pass::query()
                ->withoutOwnerScope()
                ->where('ticket_type_id', $ticketTypeId)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($passes as $pass) {
                $passType = $pass->getAttribute('owner_type');
                $passId = $pass->getAttribute('owner_id');

                if (($passType === null) !== ($passId === null)
                    || $passType !== $ownerType
                    || (string) $passId !== (string) $ownerId) {
                    throw new AuthorizationException('The ticket type has passes belonging to another owner.');
                }
            }

            $query = Pass::query()
                ->withoutOwnerScope()
                ->where('ticket_type_id', $ticketTypeId);

            $this->scopeToOwner($query, $ownerType, $ownerId)->update(['ticket_type_id' => null]);
        });
    }

    /**
     * @param  Builder<Pass>  $query
     * @return Builder<Pass>
     */
    private function scopeToOwner(Builder $query, ?string $ownerType, string | int | null $ownerId): Builder
    {
        if ($ownerType === null && $ownerId === null) {
            return $query->whereNull('owner_type')->whereNull('owner_id');
        }

        return $query->where('owner_type', $ownerType)->where('owner_id', $ownerId);
    }
}
