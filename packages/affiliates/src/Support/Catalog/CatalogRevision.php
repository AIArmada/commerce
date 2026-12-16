<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Support\Catalog;

final class CatalogRevision
{
    public static function hash(string $namespace, mixed $value): string
    {
        return hash('sha256', $namespace . '|' . self::json($value));
    }

    public static function json(mixed $value): string
    {
        return json_encode(self::normalize($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function normalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::normalize($item), $value);
        }

        ksort($value, SORT_STRING);

        return array_map(static fn (mixed $item): mixed => self::normalize($item), $value);
    }
}
