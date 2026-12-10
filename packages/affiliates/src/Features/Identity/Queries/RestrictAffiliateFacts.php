<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Queries;

use AIArmada\Affiliates\Features\Identity\Api\AffiliateFactScope;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateFactScopeReader;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateClaim;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use LogicException;

final readonly class RestrictAffiliateFacts implements AffiliateFactScopeReader
{
    public function restrict(Builder $query, AffiliateFactScope $scope): Builder
    {
        $factTable = $scope->factTable;
        $affiliateIds = $scope->affiliateIds;
        $matchFactOwner = $scope->matchFactOwner;
        $affiliate = new Affiliate;
        $claim = new AffiliateClaim;
        $connection = $affiliate->getConnection();

        if ($query->getConnection() !== $connection || $claim->getConnection() !== $connection) {
            throw new LogicException('Affiliate reporting requires a shared database connection.');
        }

        $owner = OwnerContext::resolve();

        if ($owner === null && OwnerContext::isExplicitGlobal() === false) {
            throw new AuthorizationException('Affiliate reporting requires an owner or explicit global context.');
        }

        if ($owner !== null && ($owner->exists === false || $owner->getKey() === null || $owner->getConnection() !== $connection)) {
            throw new AuthorizationException('Affiliate reporting requires a persisted owner on the reporting connection.');
        }

        $profiles = $connection->table($affiliate->getTable() . ' as reporting_affiliate')
            ->selectRaw('1')
            ->where(static function (Builder $identity): void {
                $identity->where(static function (Builder $global): void {
                    $global->whereNull('reporting_affiliate.owner_type')->whereNull('reporting_affiliate.owner_id');
                })->orWhere(static function (Builder $owned): void {
                    $owned->whereNotNull('reporting_affiliate.owner_type')->whereNotNull('reporting_affiliate.owner_id');
                });
            })
            ->whereIn('reporting_affiliate.id', $affiliateIds)
            ->whereColumn('reporting_affiliate.id', $factTable . '.affiliate_id');

        if ($owner !== null) {
            $claims = $claim->getTable();

            $profiles->where(static function (Builder $allowed) use ($owner, $claims): void {
                $allowed->where(static function (Builder $owned) use ($owner): void {
                    $owned->where('reporting_affiliate.owner_type', $owner->getMorphClass())
                        ->where('reporting_affiliate.owner_id', (string) $owner->getKey());
                })->orWhere(static function (Builder $global) use ($owner, $claims): void {
                    $global->whereNull('reporting_affiliate.owner_type')
                        ->whereNull('reporting_affiliate.owner_id')
                        ->whereExists(static function (Builder $activeClaim) use ($owner, $claims): void {
                            $activeClaim->from($claims . ' as reporting_claim')
                                ->selectRaw('1')
                                ->whereColumn('reporting_claim.affiliate_id', 'reporting_affiliate.id')
                                ->whereNull('reporting_claim.owner_type')
                                ->whereNull('reporting_claim.owner_id')
                                ->where('reporting_claim.claimant_type', $owner->getMorphClass())
                                ->where('reporting_claim.claimant_id', (string) $owner->getKey())
                                ->where('reporting_claim.status', 'active')
                                ->whereNull('reporting_claim.revoked_at');
                        });
                });
            });
        }

        if ($matchFactOwner) {
            foreach (['owner_type', 'owner_id'] as $column) {
                $profileColumn = 'reporting_affiliate.' . $column;
                $factColumn = $factTable . '.' . $column;

                $profiles->where(static function (Builder $match) use ($profileColumn, $factColumn): void {
                    $match->whereColumn($profileColumn, $factColumn)
                        ->orWhere(static function (Builder $global) use ($profileColumn, $factColumn): void {
                            $global->whereNull($profileColumn)->whereNull($factColumn);
                        });
                });
            }
        }

        return $query->whereExists($profiles);
    }
}
