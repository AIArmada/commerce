<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;

function readCommerceSupportComposerManifest(string $path): array
{
    $contents = file_get_contents($path);

    if ($contents === false) {
        throw new LogicException("Unable to read Composer manifest: {$path}");
    }

    $manifest = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);

    if (! is_array($manifest)) {
        throw new LogicException("Composer manifest must decode to an array: {$path}");
    }

    return $manifest;
}

it('keeps commerce-support source independent of downstream package namespaces', function (): void {
    $repositoryPath = dirname(__DIR__, 4);
    $manifestPaths = glob("{$repositoryPath}/packages/*/composer.json") ?: [];
    $downstreamNamespaces = [];

    foreach ($manifestPaths as $manifestPath) {
        $manifest = readCommerceSupportComposerManifest($manifestPath);

        if (($manifest['name'] ?? null) === 'aiarmada/commerce-support') {
            continue;
        }

        $autoload = $manifest['autoload'] ?? [];
        $psr4 = is_array($autoload) ? ($autoload['psr-4'] ?? []) : [];

        if (! is_array($psr4)) {
            continue;
        }

        foreach (array_keys($psr4) as $namespace) {
            if (is_string($namespace) && str_starts_with($namespace, 'AIArmada\\')) {
                $downstreamNamespaces[] = mb_rtrim($namespace, '\\');
            }
        }
    }

    $downstreamNamespaces = array_values(array_unique($downstreamNamespaces));
    sort($downstreamNamespaces);

    $violations = [];
    $filesystem = new Filesystem;

    foreach ($filesystem->allFiles("{$repositoryPath}/packages/commerce-support/src") as $file) {
        $contents = $file->getContents();

        if ($file->getRelativePathname() === 'Support/FilamentPermission.php') {
            $contents = str_replace('AIArmada\\Authz\\Support\\UserRoleChecker', '', $contents);
        }

        foreach ($downstreamNamespaces as $namespace) {
            if (str_contains($contents, "{$namespace}\\")) {
                $violations[] = "{$file->getPathname()} imports {$namespace}";
            }
        }
    }

    expect($violations)->toBe([]);
});

it('keeps commerce-support Composer requirements free of sibling packages', function (): void {
    $repositoryPath = dirname(__DIR__, 4);
    $manifest = readCommerceSupportComposerManifest(
        "{$repositoryPath}/packages/commerce-support/composer.json"
    );
    $manifestPaths = glob("{$repositoryPath}/packages/*/composer.json") ?: [];
    $siblingPackageNames = [];

    foreach ($manifestPaths as $manifestPath) {
        $siblingManifest = readCommerceSupportComposerManifest($manifestPath);
        $packageName = $siblingManifest['name'] ?? null;

        if (is_string($packageName) && $packageName !== 'aiarmada/commerce-support') {
            $siblingPackageNames[] = $packageName;
        }
    }

    $requirements = $manifest['require'] ?? [];
    $requiredSiblingPackages = is_array($requirements)
        ? array_values(array_intersect(array_keys($requirements), $siblingPackageNames))
        : [];

    expect($requiredSiblingPackages)->toBe([]);
});

it('keeps addressing composer requirements free of consumer packages', function (): void {
    $repositoryPath = dirname(__DIR__, 4);
    $manifest = readCommerceSupportComposerManifest(
        "{$repositoryPath}/packages/addressing/composer.json"
    );

    $requirements = $manifest['require'] ?? [];
    $allowed = ['php', 'aiarmada/commerce-support', 'spatie/laravel-package-tools'];
    $extra = is_array($requirements)
        ? array_values(array_diff(array_keys($requirements), $allowed))
        : [];

    expect($extra)->toBe([]);
});

it('keeps addressing source independent of consumer namespaces', function (): void {
    $consumerNamespaces = [
        'AIArmada\\Customers',
        'AIArmada\\Persons',
        'AIArmada\\Orders',
        'AIArmada\\Events',
    ];

    $repositoryPath = dirname(__DIR__, 4);
    $filesystem = new Filesystem;

    $violations = [];

    foreach ($filesystem->allFiles("{$repositoryPath}/packages/addressing/src") as $file) {
        $contents = $file->getContents();

        foreach ($consumerNamespaces as $namespace) {
            if (str_contains($contents, "{$namespace}\\")) {
                $violations[] = "{$file->getPathname()} imports {$namespace}";
            }
        }
    }

    expect($violations)->toBe([]);
});

it('keeps runtime database code free of unsupported database dialects', function (): void {
    $repositoryPath = dirname(__DIR__, 4);
    $directories = [
        ...(glob("{$repositoryPath}/packages/*/src", GLOB_ONLYDIR) ?: []),
        ...(glob("{$repositoryPath}/packages/*/config", GLOB_ONLYDIR) ?: []),
        ...(glob("{$repositoryPath}/packages/*/database", GLOB_ONLYDIR) ?: []),
        ...(glob("{$repositoryPath}/packages/*/resources", GLOB_ONLYDIR) ?: []),
        "{$repositoryPath}/stubs",
        "{$repositoryPath}/demo/app",
        "{$repositoryPath}/demo/config",
        "{$repositoryPath}/demo/database",
    ];
    $patterns = [
        '/\b(?:pdo_mysql|pdo_sqlite|pdo_sqlsrv|mysql|mariadb|sqlite|sqlsrv|sqlserver)\b/i',
        '/\b(?:mysql|mariadb|sqlite|sqlsrv|sqlserver)(?:connection|grammar|connector|processor)\b/i',
        '/\b(?:JSON_EXTRACT|JSON_UNQUOTE|JSON_CONTAINS|JSON_SEARCH|JSON_TYPE|GROUP_CONCAT|DATE_FORMAT|STRFTIME|DATE_ADD|DATE_SUB|DATEDIFF|TIMESTAMPDIFF|FIND_IN_SET|IFNULL|UNIX_TIMESTAMP)\s*\(/i',
        '/\b(?:INSERT\s+IGNORE|ON\s+DUPLICATE\s+KEY)\b/i',
    ];

    $filesystem = new Filesystem;
    $violations = [];

    foreach ($directories as $directory) {
        foreach ($filesystem->allFiles($directory) as $file) {
            if (preg_match('/(?:\.php(?:\.stub)?|\.sql)$/', $file->getFilename()) !== 1) {
                continue;
            }

            $contents = $file->getContents();

            if (str_contains($file->getPathname(), '/database/migrations/') && preg_match('/->\s*json\s*\(/i', $contents) === 1) {
                $violations[] = mb_substr($file->getPathname(), mb_strlen($repositoryPath) + 1) . ': non-JSONB migration column';
            }

            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $contents, $matches) === 1) {
                    $violations[] = mb_substr($file->getPathname(), mb_strlen($repositoryPath) + 1) . ': ' . $matches[0];
                }
            }
        }
    }

    expect($violations)->toBe([]);
});

it('keeps Commerce Support independent of development architecture tooling', function (): void {
    $package = dirname(__DIR__, 4) . '/packages/commerce-support';
    $manifest = readCommerceSupportComposerManifest($package . '/composer.json');

    expect($manifest['require'] ?? [])->not->toHaveKey('aiarmada/dune')
        ->and($manifest['require-dev'] ?? [])->not->toHaveKey('aiarmada/dune')
        ->and($manifest['scripts'] ?? [])->not->toHaveKey('arch:writes')
        ->and(is_dir($package . '/tools'))->toBeFalse();
});

it('delegates development architecture tooling to the root Dune dependency', function (): void {
    $root = dirname(__DIR__, 4);
    $manifest = readCommerceSupportComposerManifest($root . '/composer.json');

    expect($manifest['require'] ?? [])->not->toHaveKey('aiarmada/dune')
        ->and($manifest['require-dev'] ?? [])->toHaveKey('aiarmada/dune');

    foreach (glob($root . '/packages/*/composer.json') ?: [] as $path) {
        $package = readCommerceSupportComposerManifest($path);

        expect($package['require'] ?? [])->not->toHaveKey('aiarmada/dune')
            ->and($package['require-dev'] ?? [])->not->toHaveKey('aiarmada/dune')
            ->and($package['scripts'] ?? [])->not->toHaveKey('arch:writes')
            ->and(is_dir(dirname($path) . '/tools/Architecture'))->toBeFalse()
            ->and(is_file(dirname($path) . '/tools/package-check.php'))->toBeFalse()
            ->and(is_file(dirname($path) . '/tools/arch-writes.php'))->toBeFalse()
            ->and(is_file(dirname($path) . '/tools/package-phpstan.neon'))->toBeFalse()
            ->and(is_file(dirname($path) . '/tools/architecture.json'))->toBeFalse();
    }

    expect(is_dir($root . '/tools/dune-cutover'))->toBeFalse()
        ->and(is_file($root . '/.dune/pint.json'))->toBeFalse()
        ->and(is_file($root . '/.dune/rector.php'))->toBeFalse();
});

it('keeps development architecture tooling out of package runtime composition', function (): void {
    $root = dirname(__DIR__, 4);

    foreach (glob($root . '/packages/*/src', GLOB_ONLYDIR) ?: [] as $source) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $path = $file->getPathname();

            if ($file->getExtension() === 'php') {
                expect($file->getFilename())->not->toBeIn(['FeatureCatalog.php', 'FeatureModule.php', 'ExtensionRegistry.php']);
            }

            if ($file->getFilename() === 'feature.json') {
                $manifest = readCommerceSupportComposerManifest($path);

                expect($manifest['owns'] ?? null)->toBeArray();
                expect(array_is_list($manifest['owns']))->toBeTrue()
                    ->and(array_diff(array_keys($manifest), ['schema', 'name', 'owns', 'exports']))->toBe([]);
            }
        }
    }
});
