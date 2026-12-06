<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Support\FreshPostgresSchema;
use AIArmada\Docs\Contracts\PdfRenderer;
use AIArmada\Docs\Data\PdfRenderOptions;
use AIArmada\Docs\Enums\DocTemplateBlockType;
use AIArmada\Docs\Features\Lifecycle\Actions\StoreDocumentPdf;
use AIArmada\Docs\Features\Templates\Models\DocTemplate;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\Runtime\DocumentRendering;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(FreshPostgresSchema::class);

beforeEach(function (): void {
    $connection = DB::connection();

    while ($connection->transactionLevel() > 0) {
        $connection->commit();
    }
});

it('reuses identical PDF inputs and regenerates changed document and template content', function (): void {
    config()->set('docs.storage.disk', 'local');
    Storage::fake('local');
    $template = DocTemplate::factory()->create([
        'doc_type' => 'invoice',
        'layout' => [['type' => DocTemplateBlockType::NotesTerms->value, 'data' => []]],
    ]);
    $doc = Doc::factory()->create([
        'doc_type' => 'invoice',
        'doc_template_id' => $template->id,
        'notes' => 'Original notes',
    ]);

    $driver = Mockery::mock(PdfRenderer::class);
    $driver->shouldReceive('render')->times(3)->andReturn('original', 'edited', 'template changed');
    app()->instance(PdfRenderer::class, $driver);
    app()->forgetInstance(DocumentRendering::class);
    $storePdf = app(StoreDocumentPdf::class);

    $path = $storePdf->execute((string) $doc->getKey());
    expect($storePdf->execute((string) $doc->getKey()))->toBe($path);
    expect(Storage::disk('local')->get($path))->toBe('original');

    $doc->update(['notes' => 'Edited notes']);
    $editedPath = $storePdf->execute((string) $doc->getKey());
    expect($editedPath)->not->toBe($path)
        ->and(Storage::disk('local')->get($editedPath))->toBe('edited');

    $template->update(['layout' => [['type' => DocTemplateBlockType::DocumentHeader->value, 'data' => []]]]);
    $templatePath = $storePdf->execute((string) $doc->getKey());
    expect($templatePath)->not->toBe($editedPath)
        ->and(Storage::disk('local')->get($templatePath))->toBe('template changed');
});

it('retries PDF publication if document content changes while the driver is rendering', function (): void {
    config()->set('docs.storage.disk', 'local');
    Storage::fake('local');
    $template = DocTemplate::factory()->create([
        'doc_type' => 'invoice',
        'layout' => [['type' => DocTemplateBlockType::NotesTerms->value, 'data' => []]],
    ]);
    $doc = Doc::factory()->create([
        'doc_type' => 'invoice',
        'doc_template_id' => $template->id,
        'notes' => 'Before render',
    ]);

    $driver = Mockery::mock(PdfRenderer::class);
    $driver->shouldReceive('render')->once()->withArgs(
        fn (string $html, PdfRenderOptions $options): bool => str_contains($html, 'Before render'),
    )->andReturnUsing(function () use ($doc): string {
        $doc->update(['notes' => 'After render began']);

        return 'stale PDF';
    });
    $driver->shouldReceive('render')->once()->withArgs(
        fn (string $html, PdfRenderOptions $options): bool => str_contains($html, 'After render began'),
    )->andReturn('fresh PDF');

    app()->instance(PdfRenderer::class, $driver);
    app()->forgetInstance(DocumentRendering::class);
    $storePdf = app(StoreDocumentPdf::class);

    $path = $storePdf->execute((string) $doc->getKey());

    expect(Storage::disk('local')->get($path))->toBe('fresh PDF')
        ->and($storePdf->execute((string) $doc->getKey()))->toBe($path);
});
