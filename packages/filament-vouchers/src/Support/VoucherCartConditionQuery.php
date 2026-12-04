<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Support;

use AIArmada\CommerceSupport\Support\IdentifierExpression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use JsonException;

final class VoucherCartConditionQuery
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     *
     * @throws JsonException
     */
    public static function apply(Builder $query, string $voucherCode): Builder
    {
        $column = $query->getModel()->qualifyColumn('conditions');

        return $query
            ->whereNotNull($column)
            ->whereRaw(
                new IdentifierExpression('%s::jsonb @> ?::jsonb', [$column]),
                [json_encode([[
                    'type' => 'voucher',
                    'attributes' => ['voucher_code' => $voucherCode],
                ]], JSON_THROW_ON_ERROR)],
            );
    }
}
