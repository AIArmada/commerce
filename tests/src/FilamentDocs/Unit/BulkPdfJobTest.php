<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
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
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

uses(FilamentTestCase::class);

afterEach(function (): void {
    Mockery::close();
});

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
