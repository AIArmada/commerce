<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Filament\Assets\ContentHashedCss;
use AIArmada\CommerceSupport\Filament\Assets\ContentHashedJs;
use AIArmada\FilamentSignals\FilamentSignalsServiceProvider;
use Filament\Support\Assets\AssetManager;
use Filament\Support\Assets\Css;
use Filament\Support\Assets\Js;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;

afterEach(function (): void {
    Facade::clearResolvedInstances();
});

it('uses the sha256 hash of asset file contents as the version and keeps it stable', function (string $assetClass): void {
    $file = tempnam(sys_get_temp_dir(), 'commerce-asset-');
    expect($file)->toBeString();

    try {
        file_put_contents($file, 'body { color: #0e7490; }');
        $expected = hash_file('sha256', $file);

        $asset = (new $assetClass('test-asset', $file))->package('aiarmada/commerce-support');

        expect($asset->getVersion())->toBe($expected)
            ->and($asset->getVersion())->toBe($expected);

        file_put_contents($file, 'body { color: #16a34a; }');
        clearstatcache(true, $file);
        $updated = hash_file('sha256', $file);

        expect($updated)->not->toBe($expected)
            ->and($asset->getVersion())->toBe($updated);
    } finally {
        @unlink($file);
    }
})->with([
    'css' => [ContentHashedCss::class],
    'js' => [ContentHashedJs::class],
]);

it('falls back to the parent version without throwing when the asset file is missing or remote', function (string $assetClass, string $parentClass): void {
    $missingPath = sys_get_temp_dir() . '/commerce-missing-' . uniqid('', true) . '.asset';

    $missingAsset = (new $assetClass('missing-asset', $missingPath))->package('aiarmada/commerce-support');
    $expectedMissingFallback = (new $parentClass('missing-asset', $missingPath))->package('aiarmada/commerce-support')->getVersion();

    expect($missingAsset->getVersion())->toBe($expectedMissingFallback);

    $remoteUrl = 'https://cdn.example.test/assets/reporting.css';
    $remoteAsset = (new $assetClass('remote-asset', $remoteUrl))->package('aiarmada/commerce-support');
    $expectedRemoteFallback = (new $parentClass('remote-asset', $remoteUrl))->package('aiarmada/commerce-support')->getVersion();

    expect($remoteAsset->getVersion())->toBe($expectedRemoteFallback);
})->with([
    'css' => [ContentHashedCss::class, Css::class],
    'js' => [ContentHashedJs::class, Js::class],
]);

it('registers content-hashed css and js assets in filament-signals', function (): void {
    $previousApp = Facade::getFacadeApplication();
    $previousContainer = Container::getInstance();
    $container = new Container;
    $assetManager = new AssetManager;
    $container->instance(AssetManager::class, $assetManager);
    $container->bind(
        ContentHashedCss::class,
        static fn ($app, array $parameters): ContentHashedCss => new ContentHashedCss($parameters['id'], $parameters['path'] ?? null),
    );
    $container->bind(
        ContentHashedJs::class,
        static fn ($app, array $parameters): ContentHashedJs => new ContentHashedJs($parameters['id'], $parameters['path'] ?? null),
    );
    Facade::setFacadeApplication($container);
    Container::setInstance($container);

    try {
        $provider = new FilamentSignalsServiceProvider($container);
        $provider->packageBooted();

        $styles = FilamentAsset::getStyles(['aiarmada/filament-signals']);
        $scripts = FilamentAsset::getScripts(['aiarmada/filament-signals']);

        expect($styles)->toHaveCount(1)
            ->and($styles[0])->toBeInstanceOf(ContentHashedCss::class)
            ->and($styles[0]->getId())->toBe('signals-reporting')
            ->and(realpath((string) $styles[0]->getPath()))->toBe(realpath(__DIR__ . '/../../../packages/filament-signals/resources/css/reporting.css'))
            ->and($styles[0]->getVersion())->toBe(hash_file('sha256', (string) $styles[0]->getPath()))
            ->and($scripts)->toHaveCount(1)
            ->and($scripts[0])->toBeInstanceOf(ContentHashedJs::class)
            ->and($scripts[0]->getId())->toBe('signals-heatmaps')
            ->and(realpath((string) $scripts[0]->getPath()))->toBe(realpath(__DIR__ . '/../../../packages/filament-signals/resources/js/heatmaps.js'))
            ->and($scripts[0]->getVersion())->toBe(hash_file('sha256', (string) $scripts[0]->getPath()));
    } finally {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($previousApp);
        Container::setInstance($previousContainer);
    }
});
