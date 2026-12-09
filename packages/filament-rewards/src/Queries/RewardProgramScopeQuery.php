<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Queries;

use AIArmada\CommerceSupport\Support\IdentifierExpression;
use AIArmada\FilamentRewards\Resources\RewardAwardResource\RewardAwardResource;
use AIArmada\FilamentRewards\Resources\RewardBenefitItemResource\RewardBenefitItemResource;
use AIArmada\FilamentRewards\Resources\RewardProgramResource\RewardProgramResource;
use AIArmada\Rewards\Features\Benefits\Api\RewardBenefitAdminApi;
use AIArmada\Rewards\Features\Finance\Api\RewardFinanceAdminApi;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class RewardProgramScopeQuery
{
    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function applyProgramColumn(Builder $query, string $column = 'program_id'): Builder
    {
        return $query->whereIn($column, self::scopedProgramIds());
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function applyViaAward(Builder $query, string $awardColumn = 'award_id'): Builder
    {
        $awardClass = RewardAwardResource::getModel();

        return $query->whereIn(
            $awardColumn,
            $awardClass::query()->select('id')->whereIn('program_id', self::scopedProgramIds())
        );
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function applyViaItem(Builder $query, string $itemColumn = 'item_id'): Builder
    {
        $itemClass = RewardBenefitItemResource::getModel();

        return $query->whereIn(
            $itemColumn,
            $itemClass::query()->select('id')->whereIn('program_id', self::scopedProgramIds())
        );
    }

    /**
     * Project the item's O(1) stock bucket onto the catalog row.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function withBenefitStock(Builder $query): Builder
    {
        $bucketTable = app(RewardBenefitAdminApi::class)->stockBucketTable();
        $itemTable = $query->getModel()->getTable();

        self::ensureBaseColumns($query);

        return $query->addSelect(new IdentifierExpression(
            'COALESCE((SELECT b.restocked_units - b.reserved_units - b.consumed_units FROM %s WHERE b.item_id = %s), 0) + %s AS stock_available',
            [$bucketTable . ' as b', $itemTable . '.id', $itemTable . '.capacity'],
            [0],
        ));
    }

    /**
     * Project the program + currency budget bucket onto a funding row.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function withBudgetBalances(Builder $query, string $programColumn = 'program_id', string $currencyColumn = 'currency'): Builder
    {
        $model = $query->getModel();
        $bucketTable = app(RewardFinanceAdminApi::class)->budgetBucketTable();
        $program = $model->qualifyColumn($programColumn);
        $currency = $model->qualifyColumn($currencyColumn);

        self::ensureBaseColumns($query);

        return $query->addSelect(new IdentifierExpression(
            'COALESCE((SELECT b.funded_minor FROM %1$s WHERE b.program_id = %2$s AND b.currency = %3$s), 0) AS funded_minor, COALESCE((SELECT b.funded_minor - b.reserved_minor - b.net_spent_minor FROM %1$s WHERE b.program_id = %2$s AND b.currency = %3$s), 0) AS available_minor',
            [$bucketTable . ' as b', $program, $currency],
            [0],
        ));
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function withProgramTitle(Builder $query): Builder
    {
        $programClass = RewardProgramResource::getModel();
        $program = new $programClass;

        self::ensureBaseColumns($query);

        return $query->addSelect([
            'program_title' => $programClass::query()
                ->select($program->qualifyColumn('title'))
                ->whereColumn($program->getQualifiedKeyName(), $query->getModel()->qualifyColumn('program_id')),
        ]);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private static function ensureBaseColumns(Builder $query): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select($query->getModel()->getTable() . '.*');
        }

        return $query;
    }

    /**
     * Owner-scoped program id subquery. Respects the program OwnerScope
     * (and global inclusion) of the current owner context.
     *
     * @return Builder<Model>
     */
    public static function scopedProgramIds(): Builder
    {
        $programClass = RewardProgramResource::getModel();

        return $programClass::query()->select((new $programClass)->getKeyName());
    }
}
