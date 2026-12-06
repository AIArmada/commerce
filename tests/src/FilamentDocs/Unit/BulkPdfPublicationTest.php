<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\FreshPostgresSchema;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerJobContextMapper;
use AIArmada\Docs\Models\Doc;
use AIArmada\FilamentDocs\Actions\GenerateDocPdfs;
use AIArmada\FilamentDocs\EntryPoints\Jobs\GenerateDocPdfsJob;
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

afterEach(function (): void {
    Mockery::close();
});

function filamentDocs_mockPdfGeneration(): void
{
    $pdfBuilderMock = Mockery::mock(PdfBuilder::class);
    $pdfBuilderMock->shouldReceive('format')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('orientation')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('margins')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('withBrowsershot')->andReturnSelf();
    $pdfBuilderMock->shouldReceive('generatePdfContent')->andReturn('PDF CONTENT');

    Pdf::shouldReceive('html')->andReturn($pdfBuilderMock);
}

it('generates pdfs only for docs inside the job owner scope (M4)', function (): void {
    config()->set('docs.storage.disk', 'local');
    config()->set('docs.owner.enabled', true);
    config()->set('docs.owner.include_global', false);
    Storage::fake('local');
    filamentDocs_mockPdfGeneration();

    $ownerA = User::query()->create([
        'name' => 'Pdf Owner A',
        'email' => 'pdf-owner-a@example.test',
        'password' => bcrypt('password'),
    ]);
    $ownerB = User::query()->create([
        'name' => 'Pdf Owner B',
        'email' => 'pdf-owner-b@example.test',
        'password' => bcrypt('password'),
    ]);

    $docA = OwnerContext::withOwner($ownerA, fn (): Doc => Doc::factory()->create([
        'doc_type' => 'invoice',
        'doc_number' => 'INV-SAME-1',
        'pdf_path' => null,
    ]));
    $docB = OwnerContext::withOwner($ownerB, fn (): Doc => Doc::factory()->create([
        'doc_type' => 'invoice',
        'doc_number' => 'INV-SAME-1',
        'pdf_path' => null,
    ]));

    $job = new GenerateDocPdfsJob(
        [(string) $docA->getKey(), (string) $docB->getKey(), 'missing-id'],
        OwnerJobContextMapper::fromModel($ownerA),
    );

    $job->handle(app(GenerateDocPdfs::class));

    expect($docA->fresh()->pdf_path)->not()->toBeNull();
    expect($docB->fresh()->pdf_path)->toBeNull();

    $secondJob = new GenerateDocPdfsJob(
        [(string) $docB->getKey()],
        OwnerJobContextMapper::fromModel($ownerB),
    );
    $secondJob->handle(app(GenerateDocPdfs::class));

    $pathA = $docA->fresh()->pdf_path;
    $pathB = $docB->fresh()->pdf_path;
    expect($pathA)->toStartWith('docs/' . $docA->id . '/')
        ->and($pathB)->toStartWith('docs/' . $docB->id . '/')
        ->and($pathB)->not->toBe($pathA);
    Storage::disk('local')->assertExists([$pathA, $pathB]);
});
