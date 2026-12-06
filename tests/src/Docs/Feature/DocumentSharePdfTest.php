<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\FreshPostgresSchema;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Docs\Contracts\DocumentPdfPublisher;
use AIArmada\Docs\Contracts\DocumentSharing;
use AIArmada\Docs\Contracts\PdfRenderer;
use AIArmada\Docs\Data\ShareLinkAction;
use AIArmada\Docs\Data\ShareLinkData;
use AIArmada\Docs\Features\Delivery\Models\DocShareLink;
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

beforeEach(function (): void {
    config()->set('docs.storage.disk', 'local');
    Storage::fake('local');
});

function bindSharePdfRenderer(string $bytes = 'PDF CONTENT', int $times = 1): void
{
    $driver = Mockery::mock(PdfRenderer::class);
    $driver->shouldReceive('render')->times($times)->andReturn($bytes);

    app()->instance(PdfRenderer::class, $driver);
    app()->forgetInstance(DocumentRendering::class);
}

it('publishes the pdf when an authenticated pdf share link is issued and serves only the stored artifact', function (): void {
    bindSharePdfRenderer();

    $doc = Doc::factory()->create(['doc_number' => 'INV-SHARE-PDF']);

    $share = app(DocumentSharing::class)->issue((string) $doc->getKey(), new ShareLinkData(
        allowedActions: [ShareLinkAction::Pdf],
    ));

    expect($doc->fresh()->pdf_path)->not->toBeNull();

    $this->get(route('docs.share.pdf', ['token' => $share->plainToken()]))
        ->assertSuccessful()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertDownload();

    $this->get(route('docs.share.pdf', ['token' => $share->plainToken()]))
        ->assertSuccessful()
        ->assertDownload();
});

it('returns not found for a share link whose stored pdf is missing instead of rendering a new one', function (): void {
    bindSharePdfRenderer();

    $doc = Doc::factory()->create();
    $share = app(DocumentSharing::class)->issue((string) $doc->getKey(), new ShareLinkData(
        allowedActions: [ShareLinkAction::Pdf],
    ));

    $path = (string) $doc->fresh()->pdf_path;
    Storage::disk('local')->delete($path);

    $this->get(route('docs.share.pdf', ['token' => $share->plainToken()]))
        ->assertNotFound();
});

it('returns not found for a share link whose stored pdf is stale', function (): void {
    bindSharePdfRenderer();

    $doc = Doc::factory()->create();
    $share = app(DocumentSharing::class)->issue((string) $doc->getKey(), new ShareLinkData(
        allowedActions: [ShareLinkAction::Pdf],
    ));

    $doc->update(['notes' => 'Changed after publication']);

    $this->get(route('docs.share.pdf', ['token' => $share->plainToken()]))
        ->assertNotFound();
});

it('does not publish legacy pdf share links that never stored an artifact', function (): void {
    $doc = Doc::factory()->create();
    $token = 'legacy-share-token';

    DocShareLink::query()->create([
        'doc_id' => $doc->getKey(),
        'token_hash' => hash('sha256', $token),
        'allowed_actions' => [ShareLinkAction::Pdf->value],
        'expires_at' => now()->addDay(),
    ]);

    $this->get(route('docs.share.pdf', ['token' => $token]))
        ->assertNotFound();

    expect($doc->fresh()->pdf_path)->toBeNull();
});

it('revokes a pdf share link when publication fails', function (): void {
    $driver = Mockery::mock(PdfRenderer::class);
    $driver->shouldReceive('render')->once()->andThrow(new RuntimeException('renderer failed'));

    app()->instance(PdfRenderer::class, $driver);
    app()->forgetInstance(DocumentRendering::class);

    $doc = Doc::factory()->create();

    expect(fn (): mixed => app(DocumentSharing::class)->issue((string) $doc->getKey(), new ShareLinkData(
        allowedActions: [ShareLinkAction::Pdf],
    )))->toThrow(RuntimeException::class, 'renderer failed');

    expect(DocShareLink::query()->withoutOwnerScope()->where('doc_id', $doc->getKey())->count())->toBe(0)
        ->and($doc->fresh()->pdf_path)->toBeNull();
});

it('publishes owner scoped pdf share links and serves them without ambient owner context', function (): void {
    config()->set('docs.owner.enabled', true);
    config()->set('docs.owner.include_global', false);
    bindSharePdfRenderer();

    $owner = User::factory()->create();

    $doc = OwnerContext::withOwner($owner, fn (): Doc => Doc::factory()->create());
    $share = OwnerContext::withOwner($owner, fn (): mixed => app(DocumentSharing::class)->issue((string) $doc->getKey(), new ShareLinkData(
        allowedActions: [ShareLinkAction::Pdf],
    )));

    $this->get(route('docs.share.pdf', ['token' => $share->plainToken()]))
        ->assertSuccessful()
        ->assertDownload();
});
it('refuses to render or upload a pdf inside a real outer transaction', function (): void {
    $driver = Mockery::mock(PdfRenderer::class);
    $driver->shouldNotReceive('render');

    app()->instance(PdfRenderer::class, $driver);
    app()->forgetInstance(DocumentRendering::class);

    $doc = Doc::factory()->create();

    expect(fn (): mixed => DB::transaction(fn (): string => app(DocumentPdfPublisher::class)->execute((string) $doc->getKey())))
        ->toThrow(LogicException::class, 'must be published after');
});
