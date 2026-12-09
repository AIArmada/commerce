<?php

declare(strict_types=1);

namespace AIArmada\Membership\Queries;

use Illuminate\Database\Connection;
use WeakMap;

final class MembershipPivotSchema
{
    /** @var WeakMap<Connection, array<string, bool>> */
    private WeakMap $idColumns;

    public function __construct()
    {
        $this->idColumns = new WeakMap;
    }

    public function hasIdColumn(Connection $connection, string $table): bool
    {
        $columns = $this->idColumns[$connection] ?? [];

        if (! array_key_exists($table, $columns)) {
            $columns[$table] = $connection->getSchemaBuilder()->hasColumn($table, 'id');
            $this->idColumns[$connection] = $columns;
        }

        return $columns[$table];
    }
}
