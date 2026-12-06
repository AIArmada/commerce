<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\FreshPostgresSchema;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerJobContextMapper;
use AIArmada\Docs\Contracts\DocServiceInterface;
use AIArmada\Docs\Models\Doc;
use AIArmada\FilamentDocs\Actions\GenerateDocPdfs;
use AIArmada\FilamentDocs\EntryPoints\Jobs\GenerateDocPdfsJob;
use AIArmada\FilamentDocs\Support\DocBulkActions;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\LaravelPdf\Facades\Pdf;
use Spatie\LaravelPdf\PdfBuilder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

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

it('queues bulk pdf generation in chunks instead of rendering in-request (M4)', function (): void {
    Queue::fake();

    $docs = Doc::factory()->count(30)->create();

    $dispatched = DocBulkActions::dispatchPdfJobs($docs);

    expect($dispatched)->toBe(2);

    Queue::assertPushed(GenerateDocPdfsJob::class, 2);

    Queue::assertPushed(GenerateDocPdfsJob::class, fn (GenerateDocPdfsJob $job): bool => count($job->docIds) === 25);
    Queue::assertPushed(GenerateDocPdfsJob::class, fn (GenerateDocPdfsJob $job): bool => count($job->docIds) === 5);

    $notifications = sent_filament_notifications();
    expect(collect($notifications)->last()['title'])->toContain('queued');
});

it('refuses oversized bulk pdf selections (M4)', function (): void {
    Queue::fake();

    $docs = Doc::factory()->count(501)->state(fn (): array => ['id' => (string) Str::uuid7()])->make();

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $dispatched = DocBulkActions::dispatchPdfJobs($docs);

        expect($dispatched)->toBe(0)
            ->and(DB::getQueryLog())->toBeEmpty();
    } finally {
        DB::disableQueryLog();
    }

    Queue::assertNotPushed(GenerateDocPdfsJob::class);

    $notifications = sent_filament_notifications();
    expect(collect($notifications)->last()['title'])->toContain('Too many');
});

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

it('rejects global documents in tenant bulk pdf requests before queueing any jobs', function (): void {
    config()->set('docs.owner.enabled', true);
    config()->set('docs.owner.include_global', true);
    Queue::fake();

    $owner = User::factory()->create();
    $globalDoc = OwnerContext::withOwner(null, fn (): Doc => Doc::factory()->create());
    $tenantDoc = OwnerContext::withOwner($owner, fn (): Doc => Doc::factory()->create());

    OwnerContext::withOwner($owner, function () use ($globalDoc, $tenantDoc): void {
        expect(fn () => DocBulkActions::dispatchPdfJobs(new Collection([$tenantDoc, $globalDoc])))
            ->toThrow(NotFoundHttpException::class);
    });

    Queue::assertNotPushed(GenerateDocPdfsJob::class);
});

it('skips malformed document identifiers before querying the database', function (): void {
    $owner = User::factory()->create();
    $result = app(GenerateDocPdfs::class)->execute(
        ['not-a-uuid', 'not-a-uuid'],
        OwnerJobContextMapper::fromModel($owner),
    );

    expect($result)->toBe(['generated' => 0, 'skipped' => 1, 'failed' => 0]);
});

it('loads a bulk pdf batch in a single scoped document lookup', function (): void {
    config()->set('docs.owner.enabled', false);
    $docs = Doc::factory()->count(3)->create();
    $service = Mockery::mock(DocServiceInterface::class);
    $service->shouldReceive('generatePdf')->times(3)->andReturn('pdf');
    $owner = User::factory()->create();

    DB::enableQueryLog();

    try {
        $result = (new GenerateDocPdfs($service))->execute($docs->modelKeys(), OwnerJobContextMapper::fromModel($owner));
        $selects = collect(DB::getQueryLog())->filter(static fn (array $query): bool => str_contains(mb_strtolower($query['query']), 'select')
            && str_contains($query['query'], (new Doc)->getTable()));
    } finally {
        DB::disableQueryLog();
    }

    expect($result)->toBe(['generated' => 3, 'skipped' => 0, 'failed' => 0])
        ->and($selects)->toHaveCount(1);
});

it('renders case-equivalent document UUID selections only once', function (): void {
    config()->set('docs.owner.enabled', false);
    $doc = Doc::factory()->create();
    $owner = User::factory()->create();
    $service = Mockery::mock(DocServiceInterface::class);
    $service->shouldReceive('generatePdf')->once()->with((string) $doc->getKey(), true)->andReturn('pdf');

    $result = (new GenerateDocPdfs($service))->execute(
        [(string) $doc->getKey(), mb_strtoupper((string) $doc->getKey())],
        OwnerJobContextMapper::fromModel($owner),
    );

    expect($result)->toBe(['generated' => 1, 'skipped' => 0, 'failed' => 0]);
});
