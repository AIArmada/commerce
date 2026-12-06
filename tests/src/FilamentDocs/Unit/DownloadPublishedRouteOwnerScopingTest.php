<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentDocs\DownloadRouteOwnerScopingFixtures;
use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\FreshPostgresSchema;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Docs\Contracts\DocumentPdfPublisher;
use AIArmada\Docs\Contracts\PdfRenderer;
use AIArmada\Docs\Features\Lifecycle\Actions\RenderDocument;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\Runtime\DocumentRendering;
use Illuminate\Support\Facades\DB;

uses(FilamentTestCase::class, FreshPostgresSchema::class);

beforeEach(function (): void {
    $connection = DB::connection();

    while ($connection->transactionLevel() > 0) {
        $connection->commit();
    }

    DownloadRouteOwnerScopingFixtures::configure();
});

it('allows same-tenant document routes and blocks cross-tenant document routes', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Owner A',
        'email' => 'owner-a-download@example.test',
        'password' => bcrypt('password'),
    ]);

    $ownerB = User::query()->create([
        'name' => 'Owner B',
        'email' => 'owner-b-download@example.test',
        'password' => bcrypt('password'),
    ]);

    $docA = OwnerContext::withOwner($ownerA, fn (): Doc => Doc::factory()->create([
        'doc_type' => 'invoice',
        'doc_number' => "INV/2025\n0001",
    ]));

    $docB = OwnerContext::withOwner($ownerB, fn (): Doc => Doc::factory()->create([
        'doc_type' => 'invoice',
        'doc_number' => 'INV/2025 0002',
    ]));

    $driver = Mockery::mock(PdfRenderer::class);
    $driver->shouldReceive('render')->twice()->andReturn('pdf-bytes');
    app()->instance(PdfRenderer::class, $driver);
    app()->forgetInstance(DocumentRendering::class);
    app()->forgetInstance(RenderDocument::class);
    OwnerContext::withOwner($ownerA, fn () => app(DocumentPdfPublisher::class)->execute((string) $docA->getKey()));
    OwnerContext::withOwner($ownerB, fn () => app(DocumentPdfPublisher::class)->execute((string) $docB->getKey()));

    $this->actingAs($ownerA);

    $this->get(route('filament-docs.download', ['doc' => (string) $docA->getKey()]))
        ->assertOk();

    $this->get(route('filament-docs.download', ['doc' => (string) $docB->getKey()]))
        ->assertNotFound();

    $this->get(route('filament-docs.documents.view', ['doc' => (string) $docA->getKey()]))
        ->assertOk();

    $this->get(route('filament-docs.documents.view', ['doc' => (string) $docB->getKey()]))
        ->assertNotFound();
});
