<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Support\FreshPostgresSchema;
use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\Docs\Contracts\DocumentPdfPublisher;
use AIArmada\Docs\Contracts\PdfRenderer;
use AIArmada\Docs\EntryPoints\Http\Controllers\DocDownloadController;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\Runtime\DocumentRendering;
use AIArmada\Docs\Support\DocPdfPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\LaravelPdf\Facades\Pdf;
use Spatie\LaravelPdf\PdfBuilder;

uses(FilamentTestCase::class, FreshPostgresSchema::class);

beforeEach(function (): void {
    $connection = DB::connection();

    while ($connection->transactionLevel() > 0) {
        $connection->commit();
    }
});

it('generates a missing pdf before download', function (): void {
    config()->set('docs.storage.disk', 'local');
    Storage::fake('local');

    $doc = Doc::factory()->create([
        'doc_type' => 'invoice',
        'doc_number' => 'INV-ON-DEMAND',
        'pdf_path' => null,
    ]);

    $pdfBuilderMock = Mockery::mock(PdfBuilder::class);
    $pdfBuilderMock->shouldReceive('format')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('orientation')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('margins')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('withBrowsershot')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('generatePdfContent')->andReturn('PDF CONTENT');

    Pdf::shouldReceive('html')->andReturn($pdfBuilderMock);

    $response = (new DocDownloadController)((string) $doc->getKey(), app(DocumentPdfPublisher::class));

    $fresh = $doc->fresh();

    expect($response->getStatusCode())->toBe(200)
        ->and($fresh->pdf_path)->toBe(DocPdfPath::forDocument('invoice', (string) $doc->id, (string) $fresh->pdf_fingerprint));
});

it('regenerates when pdf file does not exist on disk', function (): void {
    config()->set('docs.storage.disk', 'local');
    Storage::fake('local');

    $doc = Doc::factory()->create([
        'doc_type' => 'invoice',
        'doc_number' => 'INV/2025 0001',
        'pdf_path' => 'docs/inv.pdf',
    ]);

    $pdfBuilderMock = Mockery::mock(PdfBuilder::class);
    $pdfBuilderMock->shouldReceive('format')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('orientation')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('margins')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('withBrowsershot')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('generatePdfContent')->andReturn('PDF CONTENT');

    Pdf::shouldReceive('html')->andReturn($pdfBuilderMock);

    $response = (new DocDownloadController)((string) $doc->getKey(), app(DocumentPdfPublisher::class));

    expect($response->getStatusCode())->toBe(200);
});

it('downloads a document pdf with a safe filename', function (): void {
    config()->set('docs.storage.disk', 'local');
    Storage::fake('local');

    $doc = Doc::factory()->create([
        'doc_type' => 'invoice',
        'doc_number' => "INV/2025\n0001",
    ]);
    $driver = Mockery::mock(PdfRenderer::class);
    $driver->shouldReceive('render')->once()->andReturn('pdf-bytes');
    app()->instance(PdfRenderer::class, $driver);
    app()->forgetInstance(DocumentRendering::class);
    app(DocumentPdfPublisher::class)->execute((string) $doc->getKey());

    $response = (new DocDownloadController)((string) $doc->getKey(), app(DocumentPdfPublisher::class));

    expect($response->getStatusCode())->toBe(200);
    expect($response->headers->get('content-type'))->toContain('application/pdf');

    $disposition = (string) $response->headers->get('content-disposition');
    expect($disposition)->not->toContain("\n")
        ->and($disposition)->not->toContain("\r");
});
