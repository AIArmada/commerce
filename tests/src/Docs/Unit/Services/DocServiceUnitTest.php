<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Support\FreshPostgresSchema;
use AIArmada\Docs\Contracts\DocumentLifecycle;
use AIArmada\Docs\Contracts\DocumentPdfPublisher;
use AIArmada\Docs\Contracts\DocumentVersions;
use AIArmada\Docs\Contracts\PdfRenderer;
use AIArmada\Docs\Features\Lifecycle\Actions\CalculateDocumentTotals;
use AIArmada\Docs\Features\Lifecycle\Actions\ManageDocumentRecords;
use AIArmada\Docs\Features\Numbering\Actions\SequenceManager;
use AIArmada\Docs\Features\Templates\Api\TemplatesApi;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\Numbering\DocumentNumberRegistry;
use AIArmada\Docs\Runtime\DocumentRendering;
use AIArmada\Docs\States\Draft;
use AIArmada\Docs\States\Sent;
use AIArmada\Docs\Support\DocPdfPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\LaravelPdf\Facades\Pdf;
use Spatie\LaravelPdf\PdfBuilder;

uses(FreshPostgresSchema::class);

function docsRecordService(DocumentNumberRegistry $numberRegistry, SequenceManager $sequenceManager): ManageDocumentRecords
{
    return new ManageDocumentRecords(
        $numberRegistry,
        $sequenceManager,
        new CalculateDocumentTotals,
        app(DocumentRendering::class),
        app(DocumentVersions::class),
        app(DocumentLifecycle::class),
        app(DocumentPdfPublisher::class),
        app(TemplatesApi::class),
    );
}

beforeEach(function (): void {
    $connection = DB::connection();

    while ($connection->transactionLevel() > 0) {
        $connection->commit();
    }
});

beforeEach(function (): void {
    config()->set('docs.storage.disk', 'docs');
    $this->numberRegistry = new DocumentNumberRegistry;
    $this->sequenceManager = new SequenceManager;
    $this->service = docsRecordService($this->numberRegistry, $this->sequenceManager);
});

test('generatePdf creates and stores pdf', function (): void {
    Storage::fake('docs');

    $doc = Doc::factory()->create([
        'doc_type' => 'invoice',
        'doc_number' => 'INV-001',
    ]);

    $pdfBuilderMock = Mockery::mock(PdfBuilder::class);
    $pdfBuilderMock->shouldReceive('format')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('orientation')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('margins')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('withBrowsershot')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('generatePdfContent')->andReturn('PDF CONTENT');

    Pdf::shouldReceive('html')
        ->once()
        ->withArgs(function (string $html) use ($doc) {
            return str_contains($html, $doc->doc_number);
        })
        ->andReturn($pdfBuilderMock);

    $path = $this->service->generatePdf($doc);
    $expected = DocPdfPath::forDocument('invoice', (string) $doc->id, (string) $doc->fresh()->pdf_fingerprint);

    expect($path)->toBe($expected);
    Storage::disk('docs')->assertExists($expected);
    expect($doc->fresh()->pdf_path)->toBe($expected);
});

test('generatePdf sanitizes doc_number to prevent path traversal', function (): void {
    Storage::fake('docs');

    $doc = Doc::factory()->create([
        'doc_type' => 'invoice',
        'doc_number' => 'INV/../../evil',
    ]);

    $pdfBuilderMock = Mockery::mock(PdfBuilder::class);
    $pdfBuilderMock->shouldReceive('format')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('orientation')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('margins')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('withBrowsershot')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('generatePdfContent')->andReturn('PDF CONTENT');

    Pdf::shouldReceive('html')->andReturn($pdfBuilderMock);

    $path = $this->service->generatePdf($doc);
    $expected = DocPdfPath::forDocument('invoice', (string) $doc->id, (string) $doc->fresh()->pdf_fingerprint);

    expect($path)->toBe($expected);
    Storage::disk('docs')->assertExists($expected);
    expect($doc->fresh()->pdf_path)->toBe($expected);
});

test('downloadPdf returns existing path if exists', function (): void {
    Storage::fake('docs');

    $doc = Doc::factory()->create([
        'doc_type' => 'invoice',
        'doc_number' => 'INV-001',
    ]);
    $driver = Mockery::mock(PdfRenderer::class);
    $driver->shouldReceive('render')->once()->andReturn('pdf-bytes');
    app()->instance(PdfRenderer::class, $driver);
    app()->forgetInstance(DocumentRendering::class);
    $this->service = docsRecordService($this->numberRegistry, $this->sequenceManager);
    app(DocumentPdfPublisher::class)->execute((string) $doc->getKey());

    $path = $this->service->downloadPdf($doc);
    expect($path)->toBe(DocPdfPath::forDocument('invoice', (string) $doc->id, (string) $doc->fresh()->pdf_fingerprint));
});

test('downloadPdf generates pdf if missing', function (): void {
    Storage::fake('docs');

    $doc = Doc::factory()->create([
        'doc_type' => 'invoice',
        'doc_number' => 'INV-002',
    ]);
    $doc->forceFill(['pdf_path' => 'docs/' . $doc->id . '.pdf'])->save();

    $pdfBuilderMock = Mockery::mock(PdfBuilder::class);
    $pdfBuilderMock->shouldReceive('format')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('orientation')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('margins')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('withBrowsershot')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('generatePdfContent')->andReturn('PDF CONTENT');

    Pdf::shouldReceive('html')->andReturn($pdfBuilderMock);

    $path = $this->service->downloadPdf($doc);
    expect($path)->toBe(DocPdfPath::forDocument('invoice', (string) $doc->id, (string) $doc->fresh()->pdf_fingerprint));
});

test('markAsSent marks doc as sent', function (): void {
    $doc = Doc::factory()->create([
        'status' => Draft::class,
    ]);

    $this->service->markAsSent($doc, 'Sent to test@example.com');

    expect($doc->fresh()->status->equals(Sent::class))->toBeTrue();
});
