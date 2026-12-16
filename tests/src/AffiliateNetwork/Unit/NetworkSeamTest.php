<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\AffiliateNetworkServiceProvider;
use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Contracts\CatalogReader;
use AIArmada\AffiliateNetwork\Contracts\Fulfillment;
use AIArmada\AffiliateNetwork\Contracts\NetworkLedger;
use AIArmada\AffiliateNetwork\Data\ApplicationStatus;
use AIArmada\AffiliateNetwork\Data\CatalogProgramPage;
use AIArmada\AffiliateNetwork\Data\CatalogSubjectPage;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\NetworkAffiliate;
use AIArmada\AffiliateNetwork\Data\NetworkConversionDraft;
use AIArmada\AffiliateNetwork\Data\NetworkPostedConversion;
use AIArmada\AffiliateNetwork\Data\OfferVisibility;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Data\SiteCatalogEndpoint;
use AIArmada\AffiliateNetwork\Drivers\Affiliates\AffiliatesCatalogDriver;
use AIArmada\AffiliateNetwork\Drivers\Affiliates\AffiliatesIdentityDriver;
use AIArmada\AffiliateNetwork\Drivers\Affiliates\AffiliatesLedgerDriver;
use AIArmada\AffiliateNetwork\Drivers\PayoutFulfillmentRouter;
use AIArmada\AffiliateNetwork\Drivers\RemoteCatalogHttpDriver;
use AIArmada\AffiliateNetwork\Drivers\UserKeyIdentityDriver;
use AIArmada\AffiliateNetwork\Exceptions\AffiliatesNotInstalled;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\RecordLinkCounters;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\AttributionApi;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\SyncSiteOffers;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\ApplyToOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\ApproveApplication;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferApplication;
use AIArmada\AffiliateNetwork\Features\Enrollment\Queries\ApplicationStatusQuery;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\PostConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordNetworkConversion;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\LedgerReconciliationQuery;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Data\OwnerTableReference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

function networkPackageRoot(): string
{
    return dirname(__DIR__, 4) . '/packages';
}

/**
 * @return array<int, string>
 */
function phpFilesWithNeedle(string $dir, string $needle): array
{
    $hits = [];

    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));

    /** @var SplFileInfo $file */
    foreach ($iterator as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        if (str_contains((string) file_get_contents($file->getPathname()), $needle)) {
            $hits[] = $file->getPathname();
        }
    }

    sort($hits);

    return $hits;
}

final class FakeAffiliateIdentities implements AffiliateIdentityResolver
{
    /** @param array<string, NetworkAffiliate> $affiliates */
    public function __construct(private array $affiliates = []) {}

    public function ownerTable(): ?OwnerTableReference
    {
        return null;
    }

    public function find(string $affiliateId): ?NetworkAffiliate
    {
        return $this->affiliates[$affiliateId] ?? null;
    }

    public function findAccessible(string $affiliateId): ?NetworkAffiliate
    {
        return $this->find($affiliateId);
    }

    public function accessibleCodes(array $affiliateIds): array
    {
        $codes = [];

        foreach ($affiliateIds as $id) {
            $affiliate = $this->findAccessible($id);

            if ($affiliate !== null) {
                $codes[$id] = $affiliate->code;
            }
        }

        return $codes;
    }

    public function lockForWrite(string $affiliateId, int $connectionIdentity): void {}

    public function requiresMerchantProfile(): bool
    {
        return false;
    }

    public function hasMerchantProfile(string $affiliateId): bool
    {
        return false;
    }
}

final class FakeNetworkLedger implements NetworkLedger
{
    /** @var array<int, NetworkConversionDraft> */
    public array $posted = [];

    public function post(NetworkConversionDraft $draft): ?NetworkPostedConversion
    {
        $this->posted[] = $draft;

        return new NetworkPostedConversion(
            id: 'posted-' . $draft->externalReference,
            affiliateCode: 'FAKE',
            commissionMinor: $draft->commissionMinor,
            commissionCurrency: $draft->currency,
            status: 'posted',
        );
    }

    public function findPosted(string $siteId, string $externalReference, string $eventType = 'purchase'): ?NetworkPostedConversion
    {
        foreach ($this->posted as $draft) {
            if ($draft->siteId === $siteId && $draft->externalReference === $externalReference && $draft->eventType === $eventType) {
                return new NetworkPostedConversion(
                    id: 'posted-' . $draft->externalReference,
                    affiliateCode: 'FAKE',
                    commissionMinor: $draft->commissionMinor,
                    commissionCurrency: $draft->currency,
                    status: 'posted',
                );
            }
        }

        return null;
    }

    public function voidPosting(string $siteId, string $externalReference, string $reason, string $eventType = 'purchase'): ?NetworkPostedConversion
    {
        $found = $this->findPosted($siteId, $externalReference, $eventType);

        if ($found === null) {
            return null;
        }

        return new NetworkPostedConversion(
            id: $found->id,
            affiliateCode: $found->affiliateCode,
            commissionMinor: $found->commissionMinor,
            commissionCurrency: $found->commissionCurrency,
            status: 'voided',
        );
    }

    public function adjustPosting(
        string $siteId,
        string $externalReference,
        string $adjustmentReference,
        int $deltaRevenueMinor,
        int $deltaCommissionMinor,
        string $reason,
        string $eventType = 'purchase',
    ): ?NetworkPostedConversion {
        return null;
    }

    public function rowsForLink(string $linkId): array
    {
        $rows = [];

        foreach ($this->posted as $draft) {
            if ($draft->trackingRef === $linkId) {
                $rows[] = [
                    'commission_currency' => $draft->currency,
                    'value_minor' => $draft->revenueMinor,
                    'commission_minor' => $draft->commissionMinor,
                    'conversion_type' => 'external',
                    'event_type' => $draft->eventType,
                ];
            }
        }

        return $rows;
    }

    public function postingsForExternalReference(string $externalReference): array
    {
        $rows = [];

        foreach ($this->posted as $draft) {
            if ($draft->externalReference === $externalReference) {
                $rows[] = [
                    'origin' => 'marketplace',
                    'source_scope' => $draft->siteId,
                    'source_ref' => $draft->trackingRef,
                    'commission_currency' => $draft->currency,
                    'commission_minor' => $draft->commissionMinor,
                    'event_type' => $draft->eventType,
                ];
            }
        }

        return $rows;
    }
}

final class FakeLocalCatalogReader implements CatalogReader
{
    public function snapshotPage(SiteCatalogEndpoint $site, string $programId, ?string $cursor = null, int $limit = 100): CatalogSubjectPage
    {
        return new CatalogSubjectPage(['program_id' => $programId, 'subjects' => []]);
    }

    public function programIdsPage(SiteCatalogEndpoint $site, ?string $cursor = null, int $limit = 100): CatalogProgramPage
    {
        return new CatalogProgramPage([]);
    }
}

function seamFixtures(string $domain): array
{
    $site = AffiliateSite::factory()->verified()->create(['domain' => $domain]);
    $offer = AffiliateOffer::factory()->published()->forSite($site)->create([
        'landing_url' => "https://{$domain}/landing",
        'requires_approval' => false,
        'rate_base_bp' => 1500,
        'rate_fixed_minor' => null,
        'currency' => 'MYR',
    ]);

    return [$site, $offer];
}

describe('Network seam', function (): void {
    test('affiliates references live only in network adapters', function (): void {
        $root = networkPackageRoot();

        $adapterHits = phpFilesWithNeedle($root . '/affiliate-network/src/Drivers', 'AIArmada\\Affiliates');
        $otherSrcHits = array_values(array_filter(
            phpFilesWithNeedle($root . '/affiliate-network/src', 'AIArmada\\Affiliates'),
            fn (string $path): bool => ! str_contains($path, '/src/Drivers/'),
        ));

        expect($adapterHits)->not->toBe([])
            ->and($otherSrcHits)->toBe([])
            ->and(phpFilesWithNeedle($root . '/affiliate-network/database', 'AIArmada\\Affiliates'))->toBe([])
            ->and(phpFilesWithNeedle($root . '/affiliate-network/config', 'AIArmada\\Affiliates'))->toBe([])
            ->and(phpFilesWithNeedle($root . '/filament-affiliate-network/src', 'AIArmada\\Affiliates'))->toBe([]);
    });

    test('applications file against a fake identity without affiliates models', function (): void {
        [, $offer] = seamFixtures('seam-apply.example');

        $identities = new FakeAffiliateIdentities([
            'aff-1' => new NetworkAffiliate(id: 'aff-1', code: 'SEAM1', handle: 'seam-one'),
        ]);

        app()->instance(AffiliateIdentityResolver::class, $identities);

        $application = app(ApplyToOffer::class)->execute($offer->id, 'aff-1', 'Seam application');

        expect($application->affiliate_id)->toBe('aff-1')
            ->and($application->offer_id)->toBe($offer->id);
    });

    test('unknown affiliates cannot apply', function (): void {
        [, $offer] = seamFixtures('seam-unknown.example');

        app()->instance(AffiliateIdentityResolver::class, new FakeAffiliateIdentities);

        expect(fn () => app(ApplyToOffer::class)->execute($offer->id, 'ghost'))
            ->toThrow(ModelNotFoundException::class);
    });

    test('commission math stays in the network ledger', function (): void {
        [, $offer] = seamFixtures('seam-math.example');

        app()->instance(AffiliateIdentityResolver::class, new FakeAffiliateIdentities([
            'aff-1' => new NetworkAffiliate(id: 'aff-1', code: 'SEAM1', handle: 'seam-one'),
        ]));

        $link = AffiliateOfferLink::factory()
            ->forOffer($offer)
            ->forAffiliateId('aff-1')
            ->create(['currency' => 'MYR']);

        $leg = app(PostConversionLeg::class)->execute(
            offerId: (string) $offer->id,
            affiliateId: 'aff-1',
            revenueMinor: 89900,
            currency: 'MYR',
            externalReference: 'ORDER-1',
            externalCommission: externalNetworkCommission((string) $offer->id, 'ORDER-1', 13485, 'MYR'),
            linkId: (string) $link->id,
        );

        expect($leg->commission_minor)->toBe(13485)
            ->and($leg->commission_currency)->toBe('MYR')
            ->and($leg->affiliate_id)->toBe('aff-1')
            ->and($leg->payout_minor)->toBe(13485)
            ->and($leg->fee_minor)->toBe(0)
            ->and($leg->status)->toBe(LegStatus::Posted);
    });

    test('fixed-rate offers post the fixed commission', function (): void {
        [$site] = seamFixtures('seam-fixed.example');

        app()->instance(AffiliateIdentityResolver::class, new FakeAffiliateIdentities([
            'aff-1' => new NetworkAffiliate(id: 'aff-1', code: 'SEAM1', handle: 'seam-one'),
        ]));
        $offer = AffiliateOffer::factory()->published()->forSite($site)->create([
            'landing_url' => 'https://seam-fixed.example/landing',
            'requires_approval' => false,
            'rate_base_bp' => null,
            'rate_fixed_minor' => 2500,
            'currency' => 'MYR',
        ]);
        $link = AffiliateOfferLink::factory()->forOffer($offer)->forAffiliateId('aff-1')->create();

        $leg = app(PostConversionLeg::class)->execute(
            offerId: (string) $offer->id,
            affiliateId: 'aff-1',
            revenueMinor: 99999,
            currency: null,
            externalReference: 'ORDER-2',
            externalCommission: externalNetworkCommission((string) $offer->id, 'ORDER-2', 2500, 'MYR'),
            linkId: (string) $link->id,
        );

        expect($leg->commission_minor)->toBe(2500)
            ->and($leg->commission_currency)->toBe('MYR');
    });

    test('recording without a reference keeps counters only', function (): void {
        [, $offer] = seamFixtures('seam-noledger.example');
        $link = AffiliateOfferLink::factory()->forOffer($offer)->forAffiliateId('aff-1')->create();

        app(RecordLinkCounters::class)->execute((string) $link->getKey(), 5000, 1);

        expect(NetworkConversionLeg::query()->exists())->toBeFalse()
            ->and($link->fresh()->conversions)->toBe(1);
    });

    test('reconciliation runs standalone on legs', function (): void {
        [, $offer] = seamFixtures('seam-reconcile.example');
        $offer->update(['payout_operator' => PayoutOperator::HostManual]);

        app()->instance(AffiliateIdentityResolver::class, new FakeAffiliateIdentities([
            'aff-1' => new NetworkAffiliate(id: 'aff-1', code: 'SEAM1', handle: 'seam-one'),
        ]));
        $link = AffiliateOfferLink::factory()->forOffer($offer)->forAffiliateId('aff-1')->create();

        app(RecordNetworkConversion::class)->execute(
            offerId: (string) $offer->id,
            affiliateId: 'aff-1',
            revenueMinor: 5000,
            currency: 'MYR',
            externalReference: 'ORDER-3',
            externalCommission: externalNetworkCommission((string) $offer->id, 'ORDER-3', 750, 'MYR'),
            linkId: (string) $link->getKey(),
        );

        $report = (new LedgerReconciliationQuery(app(AttributionApi::class), null))
            ->reconcileLink((string) $link->getKey());

        expect($report['match'])->toBeTrue()
            ->and($report['legs']['posted'])->toBe(1);
    });

    test('reconciliation runs against a fake ledger', function (): void {
        [, $offer] = seamFixtures('seam-reconcile-fake.example');

        app()->instance(AffiliateIdentityResolver::class, new FakeAffiliateIdentities([
            'aff-1' => new NetworkAffiliate(id: 'aff-1', code: 'SEAM1', handle: 'seam-one'),
        ]));
        $link = AffiliateOfferLink::factory()->forOffer($offer)->forAffiliateId('aff-1')->create(['currency' => 'MYR']);

        app(RecordNetworkConversion::class)->execute(
            offerId: (string) $offer->id,
            affiliateId: 'aff-1',
            revenueMinor: 5000,
            currency: 'MYR',
            externalReference: 'ORDER-4',
            externalCommission: externalNetworkCommission((string) $offer->id, 'ORDER-4', 750, 'MYR'),
            linkId: (string) $link->getKey(),
        );

        $leg = NetworkConversionLeg::query()->where('external_reference', 'ORDER-4')->firstOrFail();
        $ledger = new FakeNetworkLedger;
        $ledger->post(new NetworkConversionDraft(
            trackingRef: (string) $link->getKey(),
            offerId: (string) $offer->getKey(),
            siteId: (string) $offer->site_id,
            affiliateId: 'aff-1',
            linkCode: 'X',
            revenueMinor: 5000,
            currency: 'MYR',
            externalReference: 'ORDER-4',
            commissionMinor: $leg->payout_minor,
            occurredAt: $leg->occurred_at,
        ));

        $report = (new LedgerReconciliationQuery(app(AttributionApi::class), $ledger))
            ->reconcileLink((string) $link->getKey());

        expect($report['match'])->toBeTrue();
    });

    test('mirrored program offers use the network application flow', function (): void {
        [$site] = seamFixtures('seam-mirror.example');
        $offer = AffiliateOffer::factory()->published()->forSite($site)->create([
            'landing_url' => 'https://seam-mirror.example/landing',
            'requires_approval' => true,
            'visibility' => OfferVisibility::Public,
            'external_program_id' => 'program-vanished',
            'metadata' => ['catalog_source' => 'local'],
        ]);

        $query = app(ApplicationStatusQuery::class);

        expect($query->hasAppliedForOffer($offer->id, 'aff-1'))->toBeFalse()
            ->and($query->isApprovedForOffer($offer->id, 'aff-1'))->toBeFalse()
            ->and($query->applicationStatusForOffer($offer->id, 'aff-1'))->toBeNull();

        AffiliateOfferApplication::factory()
            ->forOffer($offer)
            ->forAffiliateId('aff-1')
            ->approved()
            ->create();

        expect($query->hasAppliedForOffer($offer->id, 'aff-1'))->toBeTrue()
            ->and($query->isApprovedForOffer($offer->id, 'aff-1'))->toBeTrue()
            ->and($query->applicationStatusForOffer($offer->id, 'aff-1'))->toBe(ApplicationStatus::Approved);
    });

    test('approvals for mirrored offers need no merchant membership', function (): void {
        [$site] = seamFixtures('seam-mirror-approve.example');
        $offer = AffiliateOffer::factory()->published()->forSite($site)->create([
            'landing_url' => 'https://seam-mirror-approve.example/landing',
            'requires_approval' => true,
            'visibility' => OfferVisibility::Public,
            'external_program_id' => 'program-1',
            'metadata' => ['catalog_source' => 'local'],
        ]);
        $application = AffiliateOfferApplication::factory()
            ->forOffer($offer)
            ->forAffiliateId('aff-1')
            ->create();

        app(ApproveApplication::class)->execute($application);

        $query = app(ApplicationStatusQuery::class);

        expect($query->isApprovedForOffer($offer->id, 'aff-1'))->toBeTrue()
            ->and($query->applicationStatusForOffer($offer->id, 'aff-1'))->toBe(ApplicationStatus::Approved);
    });

    test('status maps batch plain and mirrored offers in one flow', function (): void {
        [$site, $offer] = seamFixtures('seam-map.example');
        $programOffer = AffiliateOffer::factory()->published()->forSite($site)->create([
            'landing_url' => 'https://seam-map.example/program',
            'requires_approval' => true,
            'visibility' => OfferVisibility::Public,
            'external_program_id' => 'program-9',
            'metadata' => ['catalog_source' => 'local'],
        ]);
        AffiliateOfferApplication::factory()
            ->forOffer($offer)
            ->forAffiliateId('aff-1')
            ->approved()
            ->create();
        AffiliateOfferApplication::factory()
            ->forOffer($programOffer)
            ->forAffiliateId('aff-1')
            ->pending()
            ->create();

        $map = app(ApplicationStatusQuery::class)->applicationStatusMap('aff-1', [
            (string) $offer->getKey(),
            (string) $programOffer->getKey(),
        ]);

        expect($map[(string) $offer->getKey()])->toBe(ApplicationStatus::Approved)
            ->and($map[(string) $programOffer->getKey()])->toBe(ApplicationStatus::Pending);
    });

    test('recent pending applications use identity projections without an affiliate model', function (): void {
        [, $offer] = seamFixtures('seam-recent.example');
        app()->instance(AffiliateIdentityResolver::class, new FakeAffiliateIdentities([
            'aff-1' => new NetworkAffiliate(id: 'aff-1', code: 'SEAM1', handle: 'seam-one'),
        ]));
        $application = app(ApplyToOffer::class)->execute($offer->id, 'aff-1', 'Recent application');
        $application->forceFill(['status' => ApplicationStatus::Pending])->save();

        $record = app(EnrollmentApi::class)->recentPendingApplications()[0];

        expect($record->id)->toBe((string) $application->getKey())
            ->and($record->affiliateCode)->toBe('SEAM1')
            ->and($record->offerName)->toBe($offer->name)
            ->and(method_exists($application, 'affiliate'))->toBeFalse();
    });

    test('affiliate-owned records no longer expose cross-package ORM relations', function (): void {
        expect(method_exists(AffiliateOfferLink::class, 'affiliate'))->toBeFalse()
            ->and(method_exists(NetworkConversionLeg::class, 'affiliate'))->toBeFalse()
            ->and(method_exists(AffiliateOfferApplication::class, 'affiliate'))->toBeFalse();
    });

    test('network binds engine adapters when integration is explicitly enabled', function (): void {
        expect(app()->bound(AffiliateIdentityResolver::class))->toBeTrue()
            ->and(app(AffiliateIdentityResolver::class))->toBeInstanceOf(AffiliatesIdentityDriver::class)
            ->and(app(NetworkLedger::class))->toBeInstanceOf(AffiliatesLedgerDriver::class)
            ->and(app(Fulfillment::class))->toBeInstanceOf(PayoutFulfillmentRouter::class)
            ->and(app()->bound(AffiliateNetworkServiceProvider::LOCAL_READER_KEY))->toBeTrue()
            ->and(app(AffiliateNetworkServiceProvider::LOCAL_READER_KEY))->toBeInstanceOf(AffiliatesCatalogDriver::class)
            ->and(app(AffiliateIdentityResolver::class)->ownerTable()?->table)->toBe((new Affiliate)->getTable());
    });

    test('catalog reader bindings prefer remote and fail explicitly for local without adapters', function (): void {
        expect(app(CatalogReader::class))->toBeInstanceOf(RemoteCatalogHttpDriver::class);

        app()->offsetUnset(AffiliateNetworkServiceProvider::LOCAL_READER_KEY);

        $localSite = AffiliateSite::factory()->create([
            'domain' => 'seam-local-' . uniqid() . '.example',
            'catalog_url' => null,
        ]);

        expect(fn () => app(SyncSiteOffers::class)
            ->execute($localSite->toRecord()))
            ->toThrow(AffiliatesNotInstalled::class);

        app()->bind(AffiliateNetworkServiceProvider::LOCAL_READER_KEY, FakeLocalCatalogReader::class);
        expect(app(AffiliateNetworkServiceProvider::LOCAL_READER_KEY))->toBeInstanceOf(FakeLocalCatalogReader::class);
    });
});

test('standalone user identity supports missing and host chosen handles under strict models', function (): void {
    $user = User::factory()->create();
    $driver = app(UserKeyIdentityDriver::class);
    $preventMissingAttributes = Model::preventsAccessingMissingAttributes();
    Model::preventAccessingMissingAttributes();

    try {
        $assigned = $driver->find($user->id);
        expect($assigned->handle)->toStartWith('creator-')
            ->and($driver->find($user->id)->handle)->toBe($assigned->handle);

        Schema::table('users', function (Blueprint $table): void {
            $table->string('handle')->nullable()->unique();
        });
        expect($driver->find($user->id)->handle)->toBe($assigned->handle);

        $user->forceFill(['handle' => 'SaifReviews'])->save();
        expect($driver->find($user->id)->handle)->toBe('saifreviews');
    } finally {
        Model::preventAccessingMissingAttributes($preventMissingAttributes);
    }
});
