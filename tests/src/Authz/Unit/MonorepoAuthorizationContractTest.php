<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Authorization\Contracts\DescribesPermission;
use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\CommerceSupport\Authorization\PermissionKey;
use Illuminate\Filesystem\Filesystem;

function monorepoAuthzRepositoryPath(): string
{
    return dirname(__DIR__, 4);
}

/**
 * @return list<string>
 */
function monorepoAuthzPackageFiles(string $relativeDirectory): array
{
    $root = monorepoAuthzRepositoryPath();
    $files = [];

    foreach (glob("{$root}/packages/*", GLOB_ONLYDIR) ?: [] as $package) {
        $directory = "{$package}/{$relativeDirectory}";

        if (is_dir($directory)) {
            foreach ((new Filesystem)->allFiles($directory) as $file) {
                $files[] = $file->getPathname();
            }
        }
    }

    return $files;
}

/**
 * @return list<string>
 */
function monorepoAuthzDemoFiles(): array
{
    $root = monorepoAuthzRepositoryPath();
    $files = [];

    foreach (['app', 'config', 'database'] as $relativeDirectory) {
        $directory = "{$root}/demo/{$relativeDirectory}";

        if (is_dir($directory)) {
            foreach ((new Filesystem)->allFiles($directory) as $file) {
                $files[] = $file->getPathname();
            }
        }
    }

    return $files;
}

it('registers only canonical permission keys in the catalog', function (): void {
    $catalog = app(PermissionCatalog::class);
    $names = $catalog->allPermissionNames();

    expect($names)->not->toBeEmpty();

    foreach ($names as $name) {
        expect(PermissionKey::isValid($name))->toBeTrue("Permission [{$name}] must be a canonical key.");
    }
});

it('defines only canonical permission keys across all package permission enums', function (): void {
    $foundEnums = 0;

    foreach (monorepoAuthzPackageFiles('src') as $path) {
        if (! str_ends_with($path, '.php')) {
            continue;
        }

        $contents = (string) file_get_contents($path);

        if (! str_contains($contents, 'implements DescribesPermission')) {
            continue;
        }

        if (preg_match('/namespace\s+([^;]+);/', $contents, $nsMatch) !== 1
            || preg_match('/enum\s+([A-Za-z_][A-Za-z0-9_]*)\s*:\s*string\s+implements\s+DescribesPermission/', $contents, $enumMatch) !== 1) {
            continue;
        }

        $enumClass = mb_trim($nsMatch[1]) . '\\' . $enumMatch[1];

        expect(enum_exists($enumClass))->toBeTrue("Permission enum [{$enumClass}] must be autoloadable.")
            ->and(is_a($enumClass, DescribesPermission::class, true))->toBeTrue();

        $cases = $enumClass::cases();
        expect($cases)->not->toBeEmpty();

        foreach ($cases as $case) {
            expect(PermissionKey::isValid($case->value))
                ->toBeTrue("Enum case [{$enumClass}::{$case->name}] value [{$case->value}] must be a canonical key.");
        }

        $foundEnums++;
    }

    expect($foundEnums)->toBeGreaterThanOrEqual(6);
});

it('registers only canonical literal capability keys in package source', function (): void {
    $checked = 0;

    foreach (monorepoAuthzPackageFiles('src') as $path) {
        if (! str_ends_with($path, '.php')) {
            continue;
        }

        $contents = (string) file_get_contents($path);

        if (preg_match_all('/->registerCapability\(\s*[\'"]([^\'"]+)[\'"]/', $contents, $matches) > 0) {
            foreach ($matches[1] as $key) {
                expect(PermissionKey::isValid($key))
                    ->toBeTrue("Capability [{$key}] in [{$path}] must be a canonical key.");
                $checked++;
            }
        }
    }

    expect($checked)->toBeGreaterThanOrEqual(2);
});

it('keeps FilamentPermission out of package and demo source', function (): void {
    $violations = [];

    foreach ([...monorepoAuthzPackageFiles('src'), ...monorepoAuthzPackageFiles('config'), ...monorepoAuthzDemoFiles()] as $path) {
        if (str_contains((string) file_get_contents($path), 'FilamentPermission')) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});

it('keeps permission checks out of model policies', function (): void {
    $violations = [];

    foreach (monorepoAuthzPackageFiles('src') as $path) {
        if (! str_ends_with($path, 'Policy.php')) {
            continue;
        }

        if (preg_match('/\b(?:hasPermissionTo|hasAnyPermission|hasAllPermissions|hasDirectPermission)\s*\(/', (string) file_get_contents($path)) === 1) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});

it('keeps legacy permission-key configuration out of packages and demo', function (): void {
    $needles = [
        'authz.permissions.separator',
        'authz.permissions.case',
        'AUTHZ_PERMISSION_SEPARATOR',
        'AUTHZ_PERMISSION_CASE',
        'buildPermissionKeyUsing',
        'permissionSeparator',
        'permissionCase',
        'DocPermissions',
    ];
    $violations = [];

    foreach ([...monorepoAuthzPackageFiles('src'), ...monorepoAuthzPackageFiles('config'), ...monorepoAuthzDemoFiles()] as $path) {
        $contents = (string) file_get_contents($path);

        foreach ($needles as $needle) {
            if (str_contains($contents, $needle)) {
                $violations[] = "{$path} contains {$needle}";
            }
        }
    }

    expect($violations)->toBe([]);
});

it('registers the Purchase policy exactly once', function (): void {
    $registrations = [];

    foreach (monorepoAuthzPackageFiles('src') as $path) {
        if (preg_match_all('/Gate::policy\(\s*(?:\\\\?AIArmada\\\\Chip\\\\Features\\\\Collect\\\\Models\\\\)?Purchase::class\b/', (string) file_get_contents($path), $matches) > 0) {
            foreach ($matches[0] as $ignored) {
                $registrations[] = $path;
            }
        }
    }

    expect($registrations)->toHaveCount(1)
        ->and($registrations[0])->toEndWith('packages/chip/src/ChipServiceProvider.php');
});
