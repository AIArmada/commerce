<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Queries;

use AIArmada\Rewards\Features\Benefits\Models\RewardBenefitItem;
use AIArmada\Rewards\Features\Benefits\Models\RewardBenefitStockBucket;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Finance\Models\RewardBudgetBucket;
use AIArmada\Rewards\Features\Programs\Models\RewardProgram;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Program-boundary scoping for admin table queries.
 *
 * The program is the tenant boundary and carries the owner scope; ledger
 * tables carry no owner columns, so admin queries constrain through the
 * program instead. Programs visible in the current owner scope (plus
 * global programs where included) define the visible ledger rows.
 */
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
        return $query->whereIn(
            $awardColumn,
            RewardAward::query()->select('id')->whereIn('program_id', self::scopedProgramIds())
        );
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function applyViaItem(Builder $query, string $itemColumn = 'item_id'): Builder
    {
        return $query->whereIn(
            $itemColumn,
            RewardBenefitItem::query()->select('id')->whereIn('program_id', self::scopedProgramIds())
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
        $item = new RewardBenefitItem;
        $bucket = new RewardBenefitStockBucket;

        self::ensureBaseColumns($query);

        return $query->addSelect(DB::raw(
            'COALESCE((SELECT b.restocked_units - b.reserved_units - b.consumed_units'
            . ' FROM ' . $bucket->getTable() . ' b WHERE b.item_id = ' . $item->getTable() . '.id), 0)'
            . ' + ' . $item->getTable() . '.capacity AS stock_available'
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
        $bucket = new RewardBudgetBucket;
        $program = $model->qualifyColumn($programColumn);
        $currency = $model->qualifyColumn($currencyColumn);

        self::ensureBaseColumns($query);

        return $query->addSelect(DB::raw(
            'COALESCE((SELECT b.funded_minor FROM ' . $bucket->getTable() . ' b'
            . ' WHERE b.program_id = ' . $program . ' AND b.currency = ' . $currency . '), 0) AS funded_minor,'
            . ' COALESCE((SELECT b.funded_minor - b.reserved_minor - b.net_spent_minor FROM ' . $bucket->getTable() . ' b'
            . ' WHERE b.program_id = ' . $program . ' AND b.currency = ' . $currency . '), 0) AS available_minor'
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
        $program = new RewardProgram;

        self::ensureBaseColumns($query);

        return $query->addSelect([
            'program_title' => RewardProgram::query()
                ->select($program->qualifyColumn('title'))
                ->whereColumn($program->getQualifiedKeyName(), $query->getModel()->qualifyColumn('program_id')),
        ]);
    }

    /**
     * Project a recipient label from the configured recipient morph types.
     * The type/id expressions may be real columns or correlated subqueries
     * (for example an award-linked ledger row).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function withRecipientLabel(Builder $query, string $typeExpression, string $idExpression): Builder
    {
        $parts = [];
        $bindings = [];

        foreach ((array) config('rewards.recipient_types', []) as $type) {
            if (! is_string($type) || $type === '') {
                continue;
            }

            $class = Relation::getMorphedModel($type) ?? $type;

            if ($type === 'user' && ! class_exists($class)) {
                $class = (string) config('auth.providers.users.model', '');
            }

            if (! is_string($class) || ! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                continue;
            }

            /** @var Model $model */
            $model = new $class;
            $table = $model->getTable();
            $column = null;

            foreach (['email', 'name', 'display_name'] as $candidate) {
                if (Schema::hasColumn($table, $candidate)) {
                    $column = $candidate;

                    break;
                }
            }

            if ($column === null) {
                continue;
            }

            $parts[] = 'CASE WHEN ' . $typeExpression . ' = ? THEN'
                . ' (SELECT ' . $column . ' FROM ' . $table
                . ' WHERE ' . $model->getQualifiedKeyName() . ' = ' . $idExpression . ' LIMIT 1) END';
            $bindings[] = $type;
        }

        if ($parts === []) {
            return $query;
        }

        self::ensureBaseColumns($query);

        $labelSql = count($parts) === 1
            ? $parts[0]
            : 'COALESCE(' . implode(', ', $parts) . ')';

        return $query->selectRaw($labelSql . ' AS recipient_label', $bindings);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function withAwardRecipientLabel(Builder $query, string $awardColumn = 'award_id'): Builder
    {
        $award = new RewardAward;
        $model = $query->getModel();
        $id = $model->qualifyColumn($awardColumn);

        return self::withRecipientLabel(
            $query,
            '(SELECT recipient_type FROM ' . $award->getTable() . ' WHERE ' . $award->getQualifiedKeyName() . ' = ' . $id . ' LIMIT 1)',
            '(SELECT recipient_id FROM ' . $award->getTable() . ' WHERE ' . $award->getQualifiedKeyName() . ' = ' . $id . ' LIMIT 1)',
        );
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
     * @return Builder<RewardProgram>
     */
    public static function scopedProgramIds(): Builder
    {
        return RewardProgram::query()->select((new RewardProgram)->getKeyName());
    }
}
