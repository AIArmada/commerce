<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\FreshPostgresSchema;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Docs\Contracts\DocumentPdfPublisher;
use AIArmada\Docs\Contracts\PdfRenderer;
use AIArmada\Docs\Contracts\RichContentRendererInterface;
use AIArmada\Docs\Features\Lifecycle\Actions\RenderDocument;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\Runtime\DocumentRendering;
use AIArmada\FilamentDocs\EntryPoints\Http\Middleware\AuthorizeDocumentView;
use AIArmada\FilamentDocs\FilamentDocsServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

uses(FilamentTestCase::class, FreshPostgresSchema::class);

beforeEach(function (): void {
    $connection = DB::connection();

    while ($connection->transactionLevel() > 0) {
        $connection->commit();
    }

    config()->set('docs.owner.enabled', true);
    config()->set('docs.owner.include_global', false);

    app()->register(FilamentDocsServiceProvider::class);

    config()->set('docs.storage.disk', 'local');
    Storage::fake('local');
    Gate::define('document.view', static fn (): bool => true);

    app()->scoped(OwnerResolverInterface::class, static fn (): OwnerResolverInterface => new class implements OwnerResolverInterface
    {
        public function resolve(): ?RecordReference
        {
            $user = auth()->user();

            return EloquentRecordReference::fromModel($user instanceof Model ? $user : null);
        }
    });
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

it('renders a visible global document under its own global attachment scope', function (): void {
    config()->set('docs.owner.include_global', true);

    $owner = User::factory()->create();
    $doc = OwnerContext::withOwner(null, fn (): Doc => Doc::factory()->create([
        'doc_number' => 'INV-GLOBAL-PREVIEW',
    ]));

    $renderer = Mockery::mock(RichContentRendererInterface::class);
    $renderer->shouldReceive('render')->atLeast()->once()->andReturnUsing(function (): HtmlString {
        expect(OwnerContext::isExplicitGlobal())->toBeTrue();

        return new HtmlString('Global document content');
    });
    app()->instance(RichContentRendererInterface::class, $renderer);
    app()->forgetInstance(DocumentRendering::class);
    app()->forgetInstance(RenderDocument::class);

    $this->actingAs($owner)
        ->get(route('filament-docs.documents.view', ['doc' => $doc->getKey()]))
        ->assertOk()
        ->assertSee('INV-GLOBAL-PREVIEW');
});

it('fails closed when owner context is missing', function (): void {
    $owner = User::query()->create([
        'name' => 'Owner Missing Context',
        'email' => 'owner-missing-context@example.test',
        'password' => bcrypt('password'),
    ]);

    Storage::disk('local')->put('docs/missing-context.pdf', 'pdf-bytes');

    $doc = OwnerContext::withOwner($owner, fn (): Doc => Doc::factory()->create([
        'doc_type' => 'invoice',
        'doc_number' => 'INV-NEEDS-OWNER-001',
        'pdf_path' => 'docs/missing-context.pdf',
    ]));

    $this->actingAs($owner);
    $this->withoutExceptionHandling();

    app()->scoped(OwnerResolverInterface::class, static fn (): OwnerResolverInterface => new class implements OwnerResolverInterface
    {
        public function resolve(): ?RecordReference
        {
            return null;
        }
    });

    expect(fn (): mixed => $this->get(route('filament-docs.download', ['doc' => (string) $doc->getKey()])))
        ->toThrow(NoCurrentOwnerException::class);
});

it('revalidates prebound documents against the active tenant', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $doc = OwnerContext::withOwner($other, fn (): Doc => Doc::factory()->create());
    $this->actingAs($owner);
    $request = Request::create('/prebound');
    $route = new Route('GET', '/prebound', static fn () => response('ok'));
    $route->bind($request);
    $route->setParameter('doc', $doc);
    $request->setRouteResolver(static fn () => $route);
    $middleware = app(AuthorizeDocumentView::class);

    expect(fn () => OwnerContext::withOwner($owner, fn () => $middleware->handle($request, fn () => response('unexpected'))))
        ->toThrow(NotFoundHttpException::class);
});

it('returns not found for malformed document ids', function (): void {
    $this->actingAs(User::factory()->create())
        ->get(route('filament-docs.download', ['doc' => 'not-a-uuid']))
        ->assertNotFound();
});
