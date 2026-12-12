<?php

declare(strict_types=1);

namespace AIArmada\Docs;

use AIArmada\Docs\Contracts\DocServiceInterface;
use AIArmada\Docs\Contracts\DocumentPaymentRecorder;
use AIArmada\Docs\Contracts\DocumentSequence;
use AIArmada\Docs\Contracts\PdfRenderer;
use AIArmada\Docs\Contracts\RichContentRendererInterface;
use AIArmada\Docs\Drivers\SpatiePdfRenderer;
use AIArmada\Docs\Rendering\TiptapJsonRenderer;
use AIArmada\Docs\Runtime\DocumentRendering;
use AIArmada\Docs\Runtime\DocumentRecords;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class DocsServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('docs')
            ->hasConfigFile()
            ->hasViews()
            ->runsMigrations()
            ->discoversMigrations();
    }

    public function packageRegistered(): void
    {
        $this->app->register(Features\Approvals\FeatureServiceProvider::class);
        $this->app->register(Features\Delivery\FeatureServiceProvider::class);
        $this->app->register(Features\Lifecycle\FeatureServiceProvider::class);
        $this->app->register(Features\Numbering\FeatureServiceProvider::class);
        $this->app->register(Features\Payments\FeatureServiceProvider::class);
        $this->app->register(Features\Templates\FeatureServiceProvider::class);
        $this->app->register(Features\Versioning\FeatureServiceProvider::class);

        $this->app->scoped(Numbering\DocumentNumberRegistry::class);

        $this->app->singleton(RichContentRendererInterface::class, TiptapJsonRenderer::class);
        $this->app->singleton(PdfRenderer::class, SpatiePdfRenderer::class);

    }

    public function packageBooted(): void
    {
        $this->loadRoutesFrom(__DIR__ . '/Features/Delivery/EntryPoints/Http/routes.php');
    }

    /**
     * @return array<string>
     */
    public function provides(): array
    {
        return [
            DocumentRecords::class,
            DocServiceInterface::class,
            DocumentRendering::class,
            RichContentRendererInterface::class,
            PdfRenderer::class,
            DocumentSequence::class,
            DocumentPaymentRecorder::class,
            Numbering\DocumentNumberRegistry::class,
        ];
    }
}
