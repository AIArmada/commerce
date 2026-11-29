<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Lifecycle;

use AIArmada\Docs\Contracts\DocServiceInterface;
use AIArmada\Docs\Contracts\DocumentEInvoiceSubmissions;
use AIArmada\Docs\Contracts\DocumentLifecycle;
use AIArmada\Docs\Contracts\DocumentPdfArtifact;
use AIArmada\Docs\Contracts\DocumentPdfCleanup;
use AIArmada\Docs\Contracts\DocumentPdfPublisher;
use AIArmada\Docs\Contracts\DocumentTemplateReferences;
use AIArmada\Docs\Features\Lifecycle\Actions\DeleteDocument;
use AIArmada\Docs\Features\Lifecycle\Actions\DeleteStoredDocumentPdf;
use AIArmada\Docs\Features\Lifecycle\Actions\DetachDocumentTemplate;
use AIArmada\Docs\Features\Lifecycle\Actions\DocumentOperations;
use AIArmada\Docs\Features\Lifecycle\Actions\ManageDocEInvoiceSubmissions;
use AIArmada\Docs\Features\Lifecycle\Actions\ManageDocumentRecords;
use AIArmada\Docs\Features\Lifecycle\Actions\ManageDocuments;
use AIArmada\Docs\Features\Lifecycle\Actions\RenderDocument;
use AIArmada\Docs\Features\Lifecycle\Actions\ResolveStoredDocumentPdf;
use AIArmada\Docs\Features\Lifecycle\Actions\StoreDocumentPdf;
use AIArmada\Docs\Features\Lifecycle\Queries\LifecycleRelationModelsResolver;
use AIArmada\Docs\Platform\FeatureModule as FeatureModuleContract;
use AIArmada\Docs\Runtime\DocumentDeletion;
use AIArmada\Docs\Runtime\DocumentRecords;
use AIArmada\Docs\Runtime\DocumentRendering;
use AIArmada\Docs\Runtime\LifecycleRelationModels;
use Illuminate\Contracts\Foundation\Application;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->scoped(DocumentRecords::class, ManageDocumentRecords::class);
        $app->singleton(DocumentRendering::class, RenderDocument::class);
        $app->bind(DocumentLifecycle::class, ManageDocuments::class);
        $app->bind(DocumentDeletion::class, DeleteDocument::class);
        $app->bind(DocumentEInvoiceSubmissions::class, ManageDocEInvoiceSubmissions::class);
        $app->bind(DocumentPdfPublisher::class, StoreDocumentPdf::class);
        $app->bind(DocumentPdfArtifact::class, ResolveStoredDocumentPdf::class);
        $app->bind(DocumentTemplateReferences::class, DetachDocumentTemplate::class);
        $app->bind(DocumentPdfCleanup::class, DeleteStoredDocumentPdf::class);
        $app->bind(DocServiceInterface::class, DocumentOperations::class);
        $app->bind(LifecycleRelationModels::class, LifecycleRelationModelsResolver::class);
    }

    public function boot(Application $app): void {}
}
