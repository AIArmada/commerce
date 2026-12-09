<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Support;

use AIArmada\Affiliates\Features\Identity\Api\AffiliateAdministration;
use AIArmada\Affiliates\Features\Upline\Api\RankAdministration;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

final class RankLabelProjection
{
    /** @return Builder<Model> */
    public static function query(): Builder
    {
        /** @var class-string<Model> $affiliateClass */
        $affiliateClass = app(AffiliateAdministration::class)->affiliateModelClass();

        /** @var class-string<Model> $rankClass */
        $rankClass = app(RankAdministration::class)->rankModelClass();
        $affiliate = new $affiliateClass;
        $rank = new $rankClass;

        if ($affiliate->getConnection() !== $rank->getConnection()) {
            throw new LogicException('Rank label projection requires a shared database connection.');
        }

        $query = $rankClass::query()->select($rank->qualifyColumn('name'))
            ->whereColumn($rank->qualifyColumn('id'), $affiliate->qualifyColumn('rank_id'));

        if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            foreach (['owner_type', 'owner_id'] as $column) {
                $rankColumn = $rank->qualifyColumn($column);
                $affiliateColumn = $affiliate->qualifyColumn($column);

                $query->where(static fn (Builder $scope) => $scope->whereColumn($rankColumn, $affiliateColumn)
                    ->orWhere(static fn (Builder $global) => $global->whereNull($rankColumn)->whereNull($affiliateColumn)));
            }
        }

        return $query;
    }
}
