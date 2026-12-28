<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Contracts\ManagedProgramCommission;
use AIArmada\AffiliateNetwork\Data\NetworkAffiliate;
use AIArmada\AffiliateNetwork\Data\OfferDiscoveryFilter;
use AIArmada\AffiliateNetwork\Data\OfferSource;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\AssignOfferCoupon;
use AIArmada\AffiliateNetwork\Features\Attribution\Extensions\OfferLinkGate;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferCoupon;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Attribution\Queries\ManagedPromotionEligibility;
use AIArmada\AffiliateNetwork\Features\Attribution\Queries\ResolveOfferCouponQuery;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\CreateCategory;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\UpdateCategory;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\UpdateOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Queries\OfferDiscoveryQuery;
use AIArmada\AffiliateNetwork\Features\Catalog\Queries\ResolvePublicOfferQuery;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Links\Data\LinkGateContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function auditD42OfferForSite(AffiliateSite $site, array $attributes = []): AffiliateOffer
{
    return AffiliateOffer::factory()->published()->forSite($site)->create(array_merge([
        'requires_approval' => false,
        'visibility' => 'public',
        'currency' => 'MYR',
    ], $attributes));
}

function auditD42Affiliate(): Affiliate
{
    return Affiliate::create([
        'code' => 'D42' . uniqid(),
        'handle' => 'd42-' . uniqid(),
        'name' => 'D42 Affiliate',
        'status' => 'active',
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
}

function auditD42Link(AffiliateOffer $offer, string $affiliateId): AffiliateOfferLink
{
    $link = AffiliateOfferLink::factory()
        ->forOffer($offer)
        ->forAffiliateId($affiliateId)
        ->create(['currency' => 'MYR']);

    return $link->load('link');
}

it('fails closed for geo restrictions without a trusted country header and trusts trusted proxies', function (): void {
    $site = AffiliateSite::factory()->verified()->create(['domain' => 'd42-geo.example']);
    $offer = auditD42OfferForSite($site, ['restrictions' => ['allowed_countries' => ['MY']]]);
    $affiliate = auditD42Affiliate();
    $link = auditD42Link($offer, (string) $affiliate->getKey());
    $context = new LinkGateContext((string) $link->link->getKey(), $link->link->slug, $link->link->subject_type, $link->link->subject_id);
    $gate = app(OfferLinkGate::class);

    Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);

    try {
        app()->instance('request', Request::create('/go', 'GET', [], [], [], [
            'REMOTE_ADDR' => '203.0.113.10',
            'HTTP_CF_IPCOUNTRY' => 'MY',
        ]));

        expect($gate->blockedReason($context))->toBe('country_restricted');

        Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_FOR);
        app()->instance('request', Request::create('/go', 'GET', [], [], [], [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_CF_IPCOUNTRY' => 'MY',
        ]));

        expect($gate->blockedReason($context))->toBeNull();
    } finally {
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
    }
});

it('checks managed eligibility without locks and evaluates historical offer windows', function (): void {
    $owner = User::factory()->create();
    $site = AffiliateSite::factory()->verified()->create(['domain' => 'd42-eligibility.example']);
    $historical = CarbonImmutable::now()->subDays(2);
    $offer = auditD42OfferForSite($site, [
        'status' => 'published',
        'managed_program_id' => (string) Str::uuid(),
        'published_at' => CarbonImmutable::now()->subDays(3),
        'starts_at' => CarbonImmutable::now()->subDays(3),
        'ends_at' => CarbonImmutable::now()->subDay(),
        'payout_operator' => PayoutOperator::HostManual,
    ]);

    $catalog = Mockery::mock(CatalogApi::class);
    $catalog->shouldReceive('findOfferUnscoped')->with((string) $offer->getKey())->andReturn($offer->toRecord());
    $sites = Mockery::mock(SitesApi::class);
    $sites->shouldReceive('findByIdUnscoped')->with((string) $site->getKey())->andReturn($site->toRecord());
    $identities = Mockery::mock(AffiliateIdentityResolver::class);
    $identities->shouldReceive('find')->with('aff-d42')->andReturn(new NetworkAffiliate(
        id: 'aff-d42',
        code: 'D42',
        handle: 'd42',
        ownerType: $owner->getMorphClass(),
        ownerId: $owner->getKey(),
    ));
    $enrollments = Mockery::mock(EnrollmentApi::class);
    $enrollments->shouldReceive('allowsPromotionUnscoped')->andReturnTrue();

    $commission = new class implements ManagedProgramCommission
    {
        public bool $lock = true;

        public int $transactionLevel = -1;

        public function assertProgram(string $programId, ?string $ownerType, string | int | null $ownerId, int $connectionIdentity): void {}

        public function assertEligible(string $programId, ?string $ownerType, string | int | null $ownerId, string $affiliateId, ?string $currency, CarbonImmutable $occurredAt, int $connectionIdentity, string $siteId, string $offerId, string $operatorReference, bool $lock = true): ?string
        {
            $this->lock = $lock;
            $this->transactionLevel = DB::transactionLevel();

            return null;
        }

        public function resolve(string $programId, ?string $ownerType, string | int | null $ownerId, ?string $subjectType, ?string $subjectKey, string $affiliateId, int $revenueMinor, string $currency, string $eventType, CarbonImmutable $occurredAt, bool $commit, int $connectionIdentity, string $siteId, string $offerId, string $operatorReference, ?array $pricingFacts = null): array
        {
            return ['commission' => 0, 'schedule' => [], 'grantId' => null, 'pricingContext' => []];
        }

        public function reprice(array $schedule, int $revenueMinor): int
        {
            return 0;
        }
    };

    app()->instance(ManagedProgramCommission::class, $commission);
    $eligibility = new ManagedPromotionEligibility($catalog, $sites, $identities, $enrollments);
    $transactionLevel = DB::transactionLevel();

    expect($eligibility->allows((string) $offer->getKey(), 'aff-d42', at: $historical))->toBeTrue()
        ->and($commission->lock)->toBeFalse()
        ->and($commission->transactionLevel)->toBe($transactionLevel)
        ->and($eligibility->allows((string) $offer->getKey(), 'aff-d42'))->toBeFalse();
});

it('resolves coupons against the supplied historical timestamp', function (): void {
    $site = AffiliateSite::factory()->verified()->create(['domain' => 'd42-coupon-history.example']);
    $offer = auditD42OfferForSite($site, [
        'published_at' => CarbonImmutable::now()->subDays(3),
        'ends_at' => CarbonImmutable::now()->subDay(),
    ]);
    $coupon = AffiliateOfferCoupon::factory()->forOffer($offer)->forAffiliateId('aff-d42-history')->withCode('HIST10')->create([
        'starts_at' => CarbonImmutable::now()->subDays(3),
        'ends_at' => CarbonImmutable::now()->subDay(),
    ]);
    $query = app(ResolveOfferCouponQuery::class);

    expect($query->forSite((string) $site->getKey(), 'HIST10', CarbonImmutable::now()->subDays(2))?->id)->toBe($coupon->id)
        ->and($query->forSite((string) $site->getKey(), 'HIST10'))->toBeNull();
});

it('flips mirrored offers to manual when rates change and blocks moving offers with dependents', function (): void {
    $site = AffiliateSite::factory()->verified()->create(['domain' => 'd42-update.example']);
    $offer = auditD42OfferForSite($site, ['source' => OfferSource::Mirrored->value]);
    $otherSite = AffiliateSite::factory()->verified()->create(['domain' => 'd42-update-other.example']);

    $updated = app(UpdateOffer::class)->execute($offer, [
        'source' => OfferSource::Mirrored->value,
        'rate_base_bp' => 2400,
    ]);

    expect($updated->source)->toBe(OfferSource::Manual)
        ->and($updated->rate_base_bp)->toBe(2400);

    auditD42Link($updated, 'aff-d42-update');

    expect(fn () => app(UpdateOffer::class)->execute($updated, ['site_id' => (string) $otherSite->getKey()]))
        ->toThrow(ValidationException::class);
});

it('enforces offer time windows in public offer resolution', function (): void {
    $site = AffiliateSite::factory()->verified()->create(['domain' => 'd42-public.example']);
    $offer = auditD42OfferForSite($site, ['ends_at' => CarbonImmutable::now()->subMinute()]);

    expect(app(ResolvePublicOfferQuery::class)->find((string) $offer->getKey()))->toBeNull();

    $offer->update(['ends_at' => null, 'starts_at' => CarbonImmutable::now()->addHour()]);

    expect(app(ResolvePublicOfferQuery::class)->find((string) $offer->getKey()))->toBeNull();

    $offer->update(['starts_at' => null]);

    expect(app(ResolvePublicOfferQuery::class)->find((string) $offer->getKey())?->id)->toBe($offer->id);
});

it('rejects missing, self-parenting, and cyclic category parents', function (): void {
    $root = app(CreateCategory::class)->execute(['name' => 'Root', 'slug' => 'root']);
    $child = app(CreateCategory::class)->execute(['name' => 'Child', 'slug' => 'child', 'parent_id' => $root->id]);

    expect(fn () => app(CreateCategory::class)->execute(['name' => 'Orphan', 'parent_id' => (string) Str::uuid()]))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(UpdateCategory::class)->execute($root, ['parent_id' => $root->id]))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(UpdateCategory::class)->execute($root, ['parent_id' => $child->id]))
        ->toThrow(ValidationException::class);
});

it('locks every ancestor category while checking parent cycles during update', function (): void {
    $root = app(CreateCategory::class)->execute(['name' => 'Lock Root', 'slug' => 'lock-root']);
    $parent = app(CreateCategory::class)->execute(['name' => 'Lock Parent', 'slug' => 'lock-parent', 'parent_id' => $root->id]);
    $leaf = app(CreateCategory::class)->execute(['name' => 'Lock Leaf', 'slug' => 'lock-leaf']);

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $updated = app(UpdateCategory::class)->execute($leaf, ['parent_id' => $parent->id]);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    $lockedBindings = collect($queries)
        ->filter(static fn (array $query): bool => str_contains(mb_strtolower((string) $query['query']), 'for update'))
        ->flatMap(static fn (array $query): array => $query['bindings'])
        ->filter(static fn (mixed $binding): bool => is_string($binding))
        ->values()
        ->all();

    expect($updated->parent_id)->toBe($parent->id)
        ->and($lockedBindings)->toContain((string) $root->getKey(), (string) $parent->getKey(), (string) $leaf->getKey());
});

it('pushes discovery restriction filters into sql', function (): void {
    $site = AffiliateSite::factory()->verified()->create(['domain' => 'd42-discovery.example']);
    $blocked = auditD42OfferForSite($site, ['restrictions' => ['blocked_countries' => ['US']]]);
    $allowed = auditD42OfferForSite($site);

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $page = app(OfferDiscoveryQuery::class)->execute(new OfferDiscoveryFilter(country: 'US'));

    $ids = array_column($page->offers, 'id');

    expect($ids)->toContain($allowed->id)
        ->and($ids)->not->toContain($blocked->id)
        ->and(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'jsonb_array_elements_text')))->toBeTrue();
});

it('rejects cross-tenant coupon assignment when the caller has no authority', function (): void {
    config([
        'affiliate-network.owner.enabled' => true,
        'affiliate-network.owner.include_global' => false,
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => false,
        'affiliates.owner.auto_assign_on_create' => true,
    ]);

    $merchant = User::factory()->create();
    $creator = User::factory()->create();
    $foreign = User::factory()->create();
    $affiliate = OwnerContext::withOwner($creator, fn (): Affiliate => Affiliate::forceCreate([
        'code' => 'D42-' . uniqid(),
        'name' => 'D42 Coupon Creator',
        'status' => 'active',
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
        'owner_type' => $creator->getMorphClass(),
        'owner_id' => (string) $creator->getKey(),
    ]));
    [$site, $offer] = OwnerContext::withOwner($merchant, function () use ($merchant): array {
        $site = AffiliateSite::factory()->verified()->forOwner($merchant)->create(['domain' => 'd42-coupon-auth.example']);
        $offer = AffiliateOffer::factory()->published()->forSite($site)->create([
            'requires_approval' => false,
            'currency' => 'MYR',
            'payout_operator' => PayoutOperator::HostManual,
        ]);

        return [$site, $offer];
    });

    OwnerContext::withOwner($foreign, function () use ($offer, $affiliate): void {
        expect(fn () => app(AssignOfferCoupon::class)->execute((string) $offer->getKey(), (string) $affiliate->getKey(), 'D42CODE'))
            ->toThrow(AuthorizationException::class);
    });
});
