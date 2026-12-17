<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Contracts\CatalogReader;
use AIArmada\AffiliateNetwork\Data\CatalogProgramPage;
use AIArmada\AffiliateNetwork\Data\OfferStatus;
use AIArmada\AffiliateNetwork\Data\SiteSyncStatus;
use AIArmada\AffiliateNetwork\Drivers\RemoteCatalogHttpDriver;
use AIArmada\AffiliateNetwork\Events\OfferCatalogChanged;
use AIArmada\AffiliateNetwork\Exceptions\OfferNotFoundException;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\SyncSiteOffers;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\RecordSiteSyncStatus;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\CommerceSupport\Support\PublicHttpUrlGuard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

function catalogPage(array $subjects, ?string $nextCursor = null, bool $hasMore = false, string $programId = 'prog-1'): array
{
    return array_filter([
        'version' => 'v2',
        'program_id' => $programId,
        'currency' => 'MYR',
        'cookie_days' => 30,
        'creatives' => [],
        'subjects' => $subjects,
        'next_cursor' => $nextCursor,
        'has_more' => $hasMore || $nextCursor !== null,
        'complete' => ! $hasMore && $nextCursor === null,
    ], static fn (mixed $value): bool => $value !== null);
}

function catalogSubject(string $key, string $url, int $rateBp = 1000): array
{
    return [
        'subject_type' => 'product',
        'subject_key' => $key,
        'title' => 'Offer ' . $key,
        'url' => $url,
        'effective' => ['commission_type' => 'percentage', 'rate_bp' => $rateBp],
    ];
}

function remoteSyncSite(): AffiliateSite
{
    return AffiliateSite::factory()->verified()->create([
        'domain' => 'sync-integrity-' . uniqid() . '.example',
        'catalog_url' => 'https://merchant.test/api/catalog',
    ]);
}

function bindRemoteCatalog(): void
{
    app()->instance(CatalogReader::class, new RemoteCatalogHttpDriver(
        new PublicHttpUrlGuard(static fn (string $host): array => ['93.184.216.34']),
    ));
}

it('paginates a complete remote catalog and reports the page count', function (): void {
    $site = remoteSyncSite();
    bindRemoteCatalog();

    Http::fake([
        'https://merchant.test/api/catalog/programs/prog-1/catalog*' => function ($request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return ($query['cursor'] ?? null) === 'page-2'
                ? Http::response(catalogPage([catalogSubject('SKU-2', 'https://merchant.test/2')]))
                : Http::response(catalogPage([catalogSubject('SKU-1', 'https://merchant.test/1')], 'page-2', true));
        },
    ]);

    $result = app(SyncSiteOffers::class)->execute($site->toRecord(), 'prog-1');

    expect($result['created'])->toBe(2)
        ->and($result['pages'])->toBe(2)
        ->and($result['incomplete'])->toBeFalse()
        ->and($result['failed'])->toBe(0)
        ->and($site->fresh()->sync_status)->toBe(SiteSyncStatus::Ok)
        ->and($site->fresh()->last_successful_sync_at)->toBeNull();
});

it('never archives offers from a truncated or failing snapshot', function (): void {
    $site = remoteSyncSite();
    bindRemoteCatalog();

    Http::fakeSequence('https://merchant.test/api/catalog/programs/prog-1/catalog*')
        ->push(catalogPage([
            catalogSubject('SKU-1', 'https://merchant.test/1'),
            catalogSubject('SKU-2', 'https://merchant.test/2'),
        ]))
        ->push(catalogPage([catalogSubject('SKU-1', 'https://merchant.test/1')]));

    app(SyncSiteOffers::class)->execute($site->toRecord(), 'prog-1');

    config(['affiliate-network.sync.max_pages' => 1]);
    $site->update(['catalog_url' => 'https://merchant.test/api/catalog-partial']);
    Http::fake([
        'https://merchant.test/api/catalog-partial/programs/prog-1/catalog*' => Http::response(
            catalogPage([catalogSubject('SKU-1', 'https://merchant.test/1')], 'next-page', true),
        ),
    ]);

    $partial = app(SyncSiteOffers::class)->execute($site->toRecord(), 'prog-1');

    expect($partial['incomplete'])->toBeTrue()
        ->and($partial['archived'])->toBe(0)
        ->and($site->fresh()->sync_status)->toBe(SiteSyncStatus::Partial)
        ->and(AffiliateOffer::query()->where('subject_key', 'SKU-2')->firstOrFail()->status)->toBe(OfferStatus::Draft);
});

it('archives offers absent from a complete authoritative snapshot and records material changes', function (): void {
    $site = remoteSyncSite();
    bindRemoteCatalog();

    Http::fakeSequence('https://merchant.test/api/catalog/programs/prog-1/catalog*')
        ->push(catalogPage([
            catalogSubject('SKU-1', 'https://merchant.test/1'),
            catalogSubject('SKU-2', 'https://merchant.test/2'),
        ]))
        ->push(catalogPage([catalogSubject('SKU-1', 'https://merchant.test/1', 2000)]));

    app(SyncSiteOffers::class)->execute($site->toRecord(), 'prog-1');

    Event::fake([OfferCatalogChanged::class]);
    $result = app(SyncSiteOffers::class)->execute($site->toRecord(), 'prog-1');

    $removed = AffiliateOffer::query()->where('subject_key', 'SKU-2')->firstOrFail();

    expect($result['archived'])->toBe(1)
        ->and($result['incomplete'])->toBeFalse()
        ->and($removed->status)->toBe(OfferStatus::Archived)
        ->and($removed->metadata['catalog_removed_at'] ?? null)->not->toBeNull();

    Event::assertDispatched(OfferCatalogChanged::class, fn (OfferCatalogChanged $event): bool => $event->offerId === $removed->id && in_array('availability', $event->changes, true));
    Event::assertDispatched(OfferCatalogChanged::class, fn (OfferCatalogChanged $event): bool => $event->changes !== [] && in_array('rate_base_bp', $event->changes, true));
});

it('rejects unsafe or invalid remote destinations without creating an offer', function (): void {
    $site = remoteSyncSite();
    bindRemoteCatalog();
    Http::fake([
        'https://merchant.test/api/catalog/programs/prog-1/catalog*' => Http::response(catalogPage([
            catalogSubject('SAFE', 'https://merchant.test/safe'),
            catalogSubject('UNSAFE', 'http://127.0.0.1/admin'),
            catalogSubject('INVALID', 'javascript:alert(1)'),
        ])),
    ]);

    $result = app(SyncSiteOffers::class)->execute($site->toRecord(), 'prog-1');

    expect($result['created'])->toBe(1)
        ->and($result['failed'])->toBe(2)
        ->and($site->fresh()->sync_status)->toBe(SiteSyncStatus::Partial)
        ->and(AffiliateOffer::query()->where('subject_key', 'UNSAFE')->exists())->toBeFalse()
        ->and(AffiliateOffer::query()->where('subject_key', 'INVALID')->exists())->toBeFalse();
});

it('reports malformed program lists as failures instead of an empty successful sync', function (): void {
    $site = remoteSyncSite();
    bindRemoteCatalog();
    Http::fake(['*' => Http::response(['unexpected' => true])]);

    $result = app(SyncSiteOffers::class)->execute($site->toRecord());

    expect($result['failed'])->toBe(1)
        ->and($site->fresh()->sync_status)->toBe(SiteSyncStatus::Failed);
});

it('archives removed programs only on a complete list, skips manual offers, and restores returning offers', function (): void {
    $site = remoteSyncSite();
    bindRemoteCatalog();
    $phase = 1;

    Http::fake([
        '*' => function ($request) use (&$phase): mixed {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            if (str_ends_with($path, '/programs')) {
                if ($phase === 1) {
                    return ($query['cursor'] ?? null) === 'second'
                        ? Http::response(['data' => [['program_id' => 'prog-2']], 'complete' => true])
                        : Http::response(['data' => [['program_id' => 'prog-1']], 'next_cursor' => 'second']);
                }

                return Http::response(['data' => [['program_id' => $phase === 2 ? 'prog-2' : 'prog-1']], 'complete' => true]);
            }

            if (str_contains($path, '/programs/prog-2/catalog')) {
                return Http::response(catalogPage([catalogSubject('SKU-2', 'https://merchant.test/2')], null, false, 'prog-2'));
            }

            if (str_contains($path, '/programs/prog-1/catalog')) {
                return Http::response(catalogPage([catalogSubject('SKU-1', 'https://merchant.test/1')], null, false, 'prog-1'));
            }

            return Http::response('ok', 200);
        },
    ]);

    app(SyncSiteOffers::class)->execute($site->toRecord());
    $offer = AffiliateOffer::query()->where('subject_key', 'SKU-1')->firstOrFail();

    $phase = 2;
    $removed = app(SyncSiteOffers::class)->execute($site->toRecord());

    expect($removed['archived'])->toBe(1)
        ->and($offer->fresh()->status)->toBe(OfferStatus::Archived);

    $phase = 3;
    $restored = app(SyncSiteOffers::class)->execute($site->toRecord());

    expect($restored['updated'])->toBe(1)
        ->and($offer->fresh()->status)->toBe(OfferStatus::Draft);
});

it('keeps catalog removal idempotent and restores changed returning subjects without reviving manually archived offers', function (): void {
    $site = remoteSyncSite();
    bindRemoteCatalog();
    $phase = 1;

    Http::fake([
        '*' => function ($request) use (&$phase) {
            if (str_contains($request->url(), '/catalog')) {
                $subjects = match ($phase) {
                    1 => [catalogSubject('RETURN', 'https://merchant.test/return'), catalogSubject('ADMIN', 'https://merchant.test/admin')],
                    2, 3 => [],
                    default => [catalogSubject('RETURN', 'https://merchant.test/return', 2000), catalogSubject('ADMIN', 'https://merchant.test/admin', 3000)],
                };

                return Http::response(catalogPage($subjects));
            }

            return Http::response('ok');
        },
    ]);

    app(SyncSiteOffers::class)->execute($site->toRecord(), 'prog-1');
    $returning = AffiliateOffer::query()->where('subject_key', 'RETURN')->firstOrFail();
    $adminArchived = AffiliateOffer::query()->where('subject_key', 'ADMIN')->firstOrFail();
    $returning->update(['status' => OfferStatus::Published]);
    $adminArchived->update(['status' => OfferStatus::Archived]);

    $phase = 2;
    $removed = app(SyncSiteOffers::class)->execute($site->toRecord(), 'prog-1');
    $removalMetadata = $returning->fresh()->metadata;
    expect($removed['archived'])->toBe(1)
        ->and($removalMetadata['catalog_previous_status'])->toBe(OfferStatus::Published->value)
        ->and($adminArchived->fresh()->metadata['catalog_removed_at'] ?? null)->toBeNull();

    $phase = 3;
    Event::fake([OfferCatalogChanged::class]);
    $repeated = app(SyncSiteOffers::class)->execute($site->toRecord(), 'prog-1');
    expect($repeated['archived'])->toBe(0)
        ->and($returning->fresh()->metadata)->toBe($removalMetadata);
    Event::assertNotDispatched(OfferCatalogChanged::class);

    $phase = 4;
    $restored = app(SyncSiteOffers::class)->execute($site->toRecord(), 'prog-1');

    expect($restored['updated'])->toBe(2)
        ->and($returning->fresh()->status)->toBe(OfferStatus::Published)
        ->and($returning->fresh()->rate_base_bp)->toBe(2000)
        ->and($returning->fresh()->archived_at)->toBeNull()
        ->and($returning->fresh()->metadata['catalog_removed_at'] ?? null)->toBeNull()
        ->and($adminArchived->fresh()->status)->toBe(OfferStatus::Archived);
    Event::assertDispatched(OfferCatalogChanged::class, fn (OfferCatalogChanged $event): bool => $event->offerId === $returning->id && in_array('availability', $event->changes, true));
});

it('detects a broken remote destination with a bounded safe health check', function (): void {
    config(['affiliate-network.sync.verify_destinations' => true]);
    $site = remoteSyncSite();
    bindRemoteCatalog();
    Http::fake([
        '*' => function ($request) {
            if (str_contains($request->url(), '/catalog')) {
                return Http::response(catalogPage([
                    catalogSubject('OK', 'https://merchant.test/ok'),
                    catalogSubject('BROKEN', 'https://merchant.test/missing'),
                ]));
            }

            return str_contains($request->url(), '/missing')
                ? Http::response('missing', 404)
                : Http::response('ok', 200);
        },
    ]);

    $result = app(SyncSiteOffers::class)->execute($site->toRecord(), 'prog-1');

    expect($result['created'])->toBe(1)
        ->and($result['failed'])->toBe(1)
        ->and($site->fresh()->sync_status)->toBe(SiteSyncStatus::Partial)
        ->and(AffiliateOffer::query()->where('subject_key', 'BROKEN')->exists())->toBeFalse();
});

it('tracks stale catalogs without advancing success on partial sync', function (): void {
    $site = remoteSyncSite();
    $old = CarbonImmutable::now()->subHours(72)->startOfSecond();

    RecordSiteSyncStatusTestFixture::setLastSuccess($site, $old);
    $partial = RecordSiteSyncStatusTestFixture::partial($site);

    expect($site->fresh()->isCatalogStale())->toBeTrue()
        ->and($site->fresh()->toRecord()->isCatalogStale())->toBeTrue()
        ->and($partial->last_successful_sync_at?->equalTo($old))->toBeTrue()
        ->and($partial->sync_status)->toBe(SiteSyncStatus::Partial);
});

final class RecordSiteSyncStatusTestFixture
{
    public static function setLastSuccess(AffiliateSite $site, CarbonImmutable $at): void
    {
        $site->forceFill(['last_successful_sync_at' => $at])->save();
    }

    public static function partial(AffiliateSite $site): AffiliateSite
    {
        app(RecordSiteSyncStatus::class)->execute((string) $site->getKey(), SiteSyncStatus::Partial);

        return $site->fresh();
    }
}

it('fails closed when a newer sync generation supersedes an in-flight snapshot', function (): void {
    $site = remoteSyncSite();
    bindRemoteCatalog();
    Http::fake([
        'https://merchant.test/api/catalog/programs/prog-1/catalog*' => function () use ($site): mixed {
            app(SitesApi::class)->beginSyncGeneration($site->id);
            app(RecordSiteSyncStatus::class)->execute($site->id, SiteSyncStatus::Ok);

            return Http::response(catalogPage([catalogSubject('STALE-1', 'https://merchant.test/stale')]));
        },
    ]);

    $result = app(SyncSiteOffers::class)->execute($site->toRecord(), 'prog-1');

    expect($result['created'])->toBe(0)
        ->and($result['failed'])->toBe(1)
        ->and(AffiliateOffer::query()->where('subject_key', 'STALE-1')->exists())->toBeFalse()
        ->and($result['incomplete'])->toBeTrue()
        ->and($site->fresh()->sync_status)->toBe(SiteSyncStatus::Ok);
});

it('fences removed-program archival and final status against a newer site-wide generation', function (): void {
    $site = remoteSyncSite();
    bindRemoteCatalog();
    Http::fake([
        'https://merchant.test/api/catalog/programs/prog-1/catalog*' => Http::response(catalogPage([catalogSubject('LIVE-PROGRAM', 'https://merchant.test/live')])),
    ]);
    app(SyncSiteOffers::class)->execute($site->toRecord(), 'prog-1');
    $offer = AffiliateOffer::query()->where('subject_key', 'LIVE-PROGRAM')->firstOrFail();
    $site->update(['catalog_url' => 'https://merchant.test/api/catalog-new']);

    Http::fake([
        'https://merchant.test/api/catalog-new/programs*' => function () use ($site): mixed {
            app(SitesApi::class)->beginSyncGeneration($site->id);
            app(RecordSiteSyncStatus::class)->execute($site->id, SiteSyncStatus::Ok);

            return Http::response(['data' => [], 'complete' => true]);
        },
    ]);

    $result = app(SyncSiteOffers::class)->execute($site->toRecord());
    expect($result['archived'])->toBe(0)
        ->and($result['failed'])->toBeGreaterThan(0)
        ->and($result['incomplete'])->toBeTrue()
        ->and($offer->fresh()->status)->toBe(OfferStatus::Draft)
        ->and($site->fresh()->sync_status)->toBe(SiteSyncStatus::Ok);
});

it('reports failed removed-program archival as a partial sync', function (): void {
    $site = remoteSyncSite();
    bindRemoteCatalog();
    Http::fake([
        'https://merchant.test/api/catalog/programs/prog-1/catalog*' => Http::response(catalogPage([catalogSubject('ARCHIVE-FAILURE', 'https://merchant.test/archive')])),
    ]);
    app(SyncSiteOffers::class)->execute($site->toRecord(), 'prog-1');
    $offer = AffiliateOffer::query()->where('subject_key', 'ARCHIVE-FAILURE')->firstOrFail();
    $site->update(['catalog_url' => 'https://merchant.test/api/catalog-empty']);

    Event::listen('eloquent.updating: ' . AffiliateOffer::class, function (AffiliateOffer $updating) use ($offer): void {
        if ($updating->id === $offer->id && $updating->status === OfferStatus::Archived) {
            throw new RuntimeException('Simulated archival failure.');
        }
    });
    Http::fake(['https://merchant.test/api/catalog-empty/programs*' => Http::response(['data' => [], 'complete' => true])]);

    $result = app(SyncSiteOffers::class)->execute($site->toRecord());
    expect($result['archived'])->toBe(0)
        ->and($result['failed'])->toBe(1)
        ->and($offer->fresh()->status)->toBe(OfferStatus::Draft)
        ->and($site->fresh()->sync_status)->toBe(SiteSyncStatus::Partial)
        ->and($site->fresh()->last_successful_sync_at)->toBeNull();
});

it('never removes published offers when remote completeness evidence is malformed', function (): void {
    $site = remoteSyncSite();
    bindRemoteCatalog();
    $phase = 0;
    Http::fake(['*' => function ($request) use (&$phase) {
        if (str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/programs')) {
            return Http::response(['data' => [], 'complete' => 'false', 'has_more' => false, 'total' => '12']);
        }

        return Http::response($phase === 0
            ? catalogPage([catalogSubject('PUBLISHED', 'https://merchant.test/published')])
            : catalogPage([]) + ['subjects_complete' => 'false', 'subjects_total' => '1']);
    }]);

    app(SyncSiteOffers::class)->execute($site->toRecord(), 'prog-1');
    $offer = AffiliateOffer::query()->where('subject_key', 'PUBLISHED')->firstOrFail();
    $offer->update(['status' => OfferStatus::Published]);
    $phase = 1;

    $result = app(SyncSiteOffers::class)->execute($site->toRecord());
    expect($result['failed'])->toBe(1)
        ->and($result['archived'])->toBe(0)
        ->and($offer->fresh()->status)->toBe(OfferStatus::Published);

    expect(fn () => app(SyncSiteOffers::class)->execute($site->toRecord(), 'prog-1'))->toThrow(OfferNotFoundException::class);
    expect($offer->fresh()->status)->toBe(OfferStatus::Published);
});

it('never archives published offers on a terminal page without affirmative completeness', function (): void {
    $site = remoteSyncSite();
    bindRemoteCatalog();
    $phase = 0;
    Http::fake(['*' => function ($request) use (&$phase) {
        if (str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/programs')) {
            return Http::response(['data' => [], 'has_more' => false]);
        }

        if ($phase === 0) {
            return Http::response(catalogPage([catalogSubject('UNATTESTED', 'https://merchant.test/unattested')]));
        }

        $payload = catalogPage([]);
        unset($payload['complete']);

        return Http::response($payload);
    }]);

    app(SyncSiteOffers::class)->execute($site->toRecord(), 'prog-1');
    $offer = AffiliateOffer::query()->where('subject_key', 'UNATTESTED')->firstOrFail();
    $offer->update(['status' => OfferStatus::Published]);
    $phase = 1;

    foreach ([null, 'prog-1'] as $programId) {
        $result = app(SyncSiteOffers::class)->execute($site->toRecord(), $programId);
        expect($result['incomplete'])->toBeTrue()
            ->and($result['archived'])->toBe(0)
            ->and($offer->fresh()->status)->toBe(OfferStatus::Published);
    }
});

it('rejects non-string remote program identities before destructive archival', function (mixed $programId): void {
    $site = remoteSyncSite();
    bindRemoteCatalog();
    Http::fake(['*' => function ($request) use ($programId) {
        if (str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/programs')) {
            return Http::response(['data' => [['program_id' => $programId]], 'complete' => true]);
        }

        return Http::response(catalogPage([catalogSubject('REMOTE-ID', 'https://merchant.test/remote')]));
    }]);

    app(SyncSiteOffers::class)->execute($site->toRecord(), 'prog-1');
    $offer = AffiliateOffer::query()->where('subject_key', 'REMOTE-ID')->firstOrFail();
    $offer->update(['status' => OfferStatus::Published]);

    $beforeRequests = Http::recorded()->count();
    $result = app(SyncSiteOffers::class)->execute($site->toRecord());

    expect($result['failed'])->toBe(1)
        ->and($result['archived'])->toBe(0)
        ->and($offer->fresh()->status)->toBe(OfferStatus::Published);

    Http::assertSentCount($beforeRequests + 1);
})->with([
    'boolean identity' => [true],
    'integer identity' => [123],
    'float identity' => [1.5],
    'blank identity' => [' '],
    'padded identity' => [' prog-1 '],
]);

it('rejects malformed subject identities before updating or archiving any offer', function (mixed $subjectKey): void {
    $site = remoteSyncSite();
    bindRemoteCatalog();
    $phase = 0;
    Http::fake(['*' => function ($request) use (&$phase, $subjectKey) {
        if ($phase === 0) {
            return Http::response(catalogPage([catalogSubject('STABLE-ID', 'https://merchant.test/stable')]));
        }

        return Http::response(catalogPage([
            array_replace(catalogSubject('STABLE-ID', 'https://merchant.test/stable'), ['subject_key' => $subjectKey]),
        ]));
    }]);

    app(SyncSiteOffers::class)->execute($site->toRecord(), 'prog-1');
    $offer = AffiliateOffer::query()->where('subject_key', 'STABLE-ID')->firstOrFail();
    $offer->update(['status' => OfferStatus::Published]);
    $phase = 1;
    $beforeRequests = Http::recorded()->count();

    expect(fn () => app(SyncSiteOffers::class)->execute($site->toRecord(), 'prog-1'))->toThrow(InvalidArgumentException::class, 'Catalog subject is missing a stable subject key.')
        ->and($offer->fresh()->status)->toBe(OfferStatus::Published)
        ->and(AffiliateOffer::query()->count())->toBe(1);

    Http::assertSentCount($beforeRequests + 1);
})->with([
    'boolean identity' => [true],
    'integer identity' => [123],
    'float identity' => [1.5],
    'blank identity' => [' '],
    'padded identity' => [' prog-1 '],
]);

it('fails closed for malformed custom program pages before destructive archival', function (array $programIds): void {
    $site = remoteSyncSite();
    bindRemoteCatalog();
    Http::fake([
        'https://merchant.test/api/catalog/programs/prog-1/catalog*' => Http::response(catalogPage([catalogSubject('CUSTOM-READER', 'https://merchant.test/custom')])),
    ]);
    app(SyncSiteOffers::class)->execute($site->toRecord(), 'prog-1');
    $offer = AffiliateOffer::query()->where('subject_key', 'CUSTOM-READER')->firstOrFail();
    $offer->update(['status' => OfferStatus::Published]);

    $reader = Mockery::mock(CatalogReader::class);
    $reader->shouldReceive('programIdsPage')->once()->andReturnUsing(fn () => new CatalogProgramPage($programIds, complete: true));
    $reader->shouldNotReceive('snapshotPage');
    app()->instance(CatalogReader::class, $reader);

    $result = app(SyncSiteOffers::class)->execute($site->toRecord());

    expect($result['failed'])->toBe(1)
        ->and($result['archived'])->toBe(0)
        ->and($offer->fresh()->status)->toBe(OfferStatus::Published);
})->with([
    'empty identity' => [['']],
    'padded identity' => [[' prog-1 ']],
    'non-string identity' => [[123]],
    'non-list identities' => [['program' => 'prog-1']],
]);
