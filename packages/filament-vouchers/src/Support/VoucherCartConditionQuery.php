<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Support;

use AIArmada\CommerceSupport\Support\ConnectionDriver;
use AIArmada\CommerceSupport\Support\IdentifierExpression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use JsonException;
use RuntimeException;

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
        $connection = $query->getConnection();
        $driver = ConnectionDriver::name($connection);
        $column = $query->getModel()->qualifyColumn('conditions');

        return match ($driver) {
            'pgsql' => $query
                ->whereNotNull($column)
                ->whereRaw(
                    new IdentifierExpression('%s::jsonb @> ?::jsonb', [$column]),
                    [json_encode([[
                        'type' => 'voucher',
                        'attributes' => ['voucher_code' => $voucherCode],
                    ]], JSON_THROW_ON_ERROR)],
                ),
            'mysql', 'mariadb' => $query
                ->whereNotNull($column)
                ->whereRaw(
                    new IdentifierExpression('JSON_VALID(%s) = 1 AND JSON_CONTAINS(%s, ?)', [$column, $column]),
                    [json_encode([
                        'type' => 'voucher',
                        'attributes' => ['voucher_code' => $voucherCode],
                    ], JSON_THROW_ON_ERROR)],
                ),
            'sqlite' => $query
                ->whereNotNull($column)
                ->whereRaw(
                    new IdentifierExpression('EXISTS (SELECT 1 FROM json_each(%s) AS voucher_condition '
                    . "WHERE voucher_condition.type = 'object' "
                    . "AND json_extract(voucher_condition.value, '$.type') = ? "
                    . "AND json_extract(voucher_condition.value, '$.attributes.voucher_code') = ?)", [$column]),
                    ['voucher', $voucherCode],
                ),
            default => throw new RuntimeException("Unsupported database driver [{$driver}] for voucher cart condition queries."),
        };
    }
}
