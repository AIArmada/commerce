<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Titles\Support;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use PDO;
use RuntimeException;

final readonly class TitleSortOrderExpression implements Expression
{
    /** @param array<string, int> $orders */
    public function __construct(
        private PDO $pdo,
        private array $orders,
    ) {}

    public function getValue(Grammar $grammar): string
    {
        $cases = [];

        foreach ($this->orders as $id => $order) {
            $quotedId = $this->pdo->quote($id);

            if ($quotedId === false) {
                throw new RuntimeException('Unable to quote title identifier.');
            }

            $cases[] = "WHEN {$quotedId} THEN {$order}";
        }

        return 'CASE ' . $grammar->wrap('id') . ' ' . implode(' ', $cases) . ' ELSE ' . $grammar->wrap('sort_order') . ' END';
    }
}
