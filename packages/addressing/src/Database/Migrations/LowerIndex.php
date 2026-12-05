<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Database\Migrations;

use Illuminate\Support\Facades\Schema;

final class LowerIndex
{
    public static function create(string $table, string $column, string $index): void
    {
        $connection = Schema::getConnection();
        $grammar = $connection->getQueryGrammar();

        $sql = sprintf(
            'CREATE INDEX %s ON %s (LOWER(%s))',
            $grammar->wrap($index),
            $grammar->wrapTable($table),
            $grammar->wrap($column),
        );

        $connection->statement($sql);
    }
}
