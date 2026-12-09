<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\Support;

use Generator;

final class ExplorerCsv
{
    /**
     * @param  list<array{dimensions: array<string, string|null>, value: string|null}>  $rows
     * @return Generator<int, string>
     */
    public static function lines(array $rows): Generator
    {
        $dimensions = array_keys($rows[0]['dimensions'] ?? []);
        yield self::line([...$dimensions, 'value']);

        foreach ($rows as $row) {
            $cells = [];

            foreach ($dimensions as $dimension) {
                $value = $row['dimensions'][$dimension] ?? '';

                if (preg_match('/\\A[\\s\\x00-\\x1f]*[=+@-]|\\A[\\x00-\\x1f]/u', $value) === 1) {
                    $value = "'" . $value;
                }

                $cells[] = $value;
            }

            yield self::line([...$cells, $row['value'] ?? '']);
        }
    }

    /** @param  list<string>  $cells */
    private static function line(array $cells): string
    {
        return implode(',', array_map(static fn (string $cell): string => '"' . str_replace('"', '""', $cell) . '"', $cells)) . "\r\n";
    }
}
