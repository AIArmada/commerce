<?php

declare(strict_types=1);

namespace AIArmada\Docs;

use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\Docs\Contracts\DocServiceInterface;
use AIArmada\Docs\Contracts\DocumentPaymentRecorder;
use AIArmada\Docs\Contracts\DocumentSequence;
use AIArmada\Docs\Contracts\PdfRenderer;
use AIArmada\Docs\Contracts\RichContentRendererInterface;
use AIArmada\Docs\Drivers\SpatiePdfRenderer;
use AIArmada\Docs\Features\Approvals\Models\DocApproval;
use AIArmada\Docs\Features\Delivery\Models\DocEmailTemplate;
use AIArmada\Docs\Features\Numbering\Models\DocSequence;
use AIArmada\Docs\Features\Templates\Models\DocTemplate;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\Policies\DocApprovalPolicy;
use AIArmada\Docs\Policies\DocEmailTemplatePolicy;
use AIArmada\Docs\Policies\DocPolicy;
use AIArmada\Docs\Policies\DocSequencePolicy;
use AIArmada\Docs\Policies\DocTemplatePolicy;
use AIArmada\Docs\Rendering\TiptapJsonRenderer;
use AIArmada\Docs\Runtime\DocumentRecords;
use AIArmada\Docs\Runtime\DocumentRendering;
use Illuminate\Support\Facades\Gate;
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
        Gate::policy(Doc::class, DocPolicy::class);
        Gate::policy(DocTemplate::class, DocTemplatePolicy::class);
        Gate::policy(DocSequence::class, DocSequencePolicy::class);
        Gate::policy(DocEmailTemplate::class, DocEmailTemplatePolicy::class);
        Gate::policy(DocApproval::class, DocApprovalPolicy::class);

        if ($this->app->bound(PermissionCatalog::class)) {
            $this->app->make(PermissionCatalog::class)->registerModelActions(DocApproval::class, ['approve']);
        }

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
