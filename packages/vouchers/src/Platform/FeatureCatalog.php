<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Platform;

final class FeatureCatalog
{
    /** @var array<string, array{features: array<string, string>, owners: array<string, string>, writes: array<string, list<string>>, extensions: array<string, list<class-string>>}> */
    private static array $memory = [];

    public static function flushMemory(): void
    {
        self::$memory = [];
    }

    /** @return array{features: array<string, string>, owners: array<string, string>, writes: array<string, list<string>>, extensions: array<string, list<class-string>>} */
    public static function load(string $root, string $packageNamespace, string $sourceDir = 'src'): array
    {
        $key = mb_rtrim($root, '/') . '|' . mb_trim($packageNamespace, '\\') . '|' . mb_trim($sourceDir, '/');

        return self::$memory[$key] ??= self::scan($root, $packageNamespace, $sourceDir);
    }

    /** @return array{features: array<string, string>, owners: array<string, string>, writes: array<string, list<string>>, extensions: array<string, list<class-string>>} */
    public static function scan(string $root, string $packageNamespace, string $sourceDir = 'src'): array
    {
        return CatalogScanner::scan(mb_rtrim($root, '/') . '/' . mb_trim($sourceDir, '/'), mb_trim($packageNamespace, '\\'), 'FeatureModule');
    }
}
