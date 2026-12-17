<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Data\SiteCatalogEndpoint;
use AIArmada\AffiliateNetwork\Drivers\Affiliates\AffiliatesCatalogDriver;
use AIArmada\AffiliateNetwork\Exceptions\OfferNotFoundException;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Enums\ProgramVisibility;
use AIArmada\Affiliates\Features\Programs\Api\MerchantCatalog;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\NullOwnerResolver;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;

function createOwnedProgram(object $owner, string $suffix): AffiliateProgram
{
    return OwnerContext::withOwner($owner, fn (): AffiliateProgram => AffiliateProgram::create([
        'name' => 'Reader Program ' . $suffix,
        'slug' => 'reader-program-' . $suffix . '-' . uniqid(),
        'status' => ProgramStatus::Active,
        'visibility' => ProgramVisibility::Public,
        'requires_approval' => false,
        'commission_type' => CommissionType::Percentage,
        'default_commission_rate_basis_points' => 1200,
        'cookie_lifetime_days' => 30,
    ]));
}

function createOwnedSite(object $owner, string $suffix): AffiliateSite
{
    return OwnerContext::withOwner($owner, fn (): AffiliateSite => AffiliateSite::factory()
        ->verified()
        ->forOwner($owner)
        ->create(['domain' => "reader-{$suffix}-" . uniqid() . '.example.com']));
}

function catalogEndpoint(AffiliateSite $site): SiteCatalogEndpoint
{
    return new SiteCatalogEndpoint(
        siteId: (string) $site->getKey(),
        domain: (string) $site->domain,
        catalogUrl: $site->catalog_url,
        catalogTokenEncrypted: $site->catalog_token_encrypted,
        ownerType: $site->owner_type,
        ownerId: $site->owner_id,
    );
}

beforeEach(function (): void {
    config([
        'affiliate-network.owner.enabled' => true,
        'affiliate-network.owner.include_global' => false,
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => false,
    ]);

    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);

    $this->reader = app(AffiliatesCatalogDriver::class);
});

describe('AffiliatesCatalogDriver', function (): void {
    test('lists only the site owner programs', function (): void {
        $ownerA = User::factory()->create();
        $ownerB = User::factory()->create();

        $siteA = createOwnedSite($ownerA, 'a');
        $programA = createOwnedProgram($ownerA, 'a');
        createOwnedProgram($ownerB, 'b');

        $ids = $this->reader->programIdsPage(catalogEndpoint($siteA))->programIds;

        expect($ids)->toBe([(string) $programA->getKey()]);
    });

    test('ignores ambient context and scopes to the site owner', function (): void {
        $ownerA = User::factory()->create();
        $ownerB = User::factory()->create();

        app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

        $siteA = createOwnedSite($ownerA, 'a');
        $programA = createOwnedProgram($ownerA, 'a');
        createOwnedProgram($ownerB, 'b');

        expect($this->reader->programIdsPage(catalogEndpoint($siteA))->programIds)->toBe([(string) $programA->getKey()])
            ->and($this->reader->snapshotPage(catalogEndpoint($siteA), (string) $programA->getKey())->snapshot['program_id'])
            ->toBe((string) $programA->getKey());
    });

    test('snapshot resolves the site owner program', function (): void {
        $owner = User::factory()->create();
        $site = createOwnedSite($owner, 'a');
        $program = createOwnedProgram($owner, 'a');

        $snapshot = $this->reader->snapshotPage(catalogEndpoint($site), (string) $program->getKey())->snapshot;

        expect($snapshot['program_id'])->toBe((string) $program->getKey())
            ->and($snapshot['subjects'])->toBeArray();
    });

    test('snapshot rejects programs owned by another owner', function (): void {
        $ownerA = User::factory()->create();
        $ownerB = User::factory()->create();

        $siteA = createOwnedSite($ownerA, 'a');
        $programB = createOwnedProgram($ownerB, 'b');

        $this->reader->snapshotPage(catalogEndpoint($siteA), (string) $programB->getKey());
    })->throws(OfferNotFoundException::class);

    test('lists every program when owner scoping is disabled', function (): void {
        config([
            'affiliate-network.owner.enabled' => false,
            'affiliates.owner.enabled' => false,
        ]);

        $site = AffiliateSite::factory()->verified()->create([
            'domain' => 'reader-open-' . uniqid() . '.example.com',
        ]);
        $programA = createOwnedProgram(User::factory()->create(), 'a');
        $programB = createOwnedProgram(User::factory()->create(), 'b');

        $ids = $this->reader->programIdsPage(catalogEndpoint($site))->programIds;

        expect($ids)->toHaveCount(2)
            ->and($ids)->toContain((string) $programA->getKey(), (string) $programB->getKey());
    });
});

test('native program reader rejects malformed and contradictory completeness evidence', function (array $flags): void {
    $owner = User::factory()->create();
    $site = createOwnedSite($owner, 'invalid-envelope');
    $catalog = Mockery::mock(MerchantCatalog::class);
    $catalog->shouldReceive('availableProgramsPage')->once()->andReturn($flags + [
        'data' => [],
        'next_cursor' => null,
        'has_more' => false,
        'complete' => true,
        'revision' => 'revision',
        'total' => 0,
    ]);

    expect(fn () => (new AffiliatesCatalogDriver($catalog))->programIdsPage(catalogEndpoint($site)))
        ->toThrow(OfferNotFoundException::class);
})->with([
    'string continuation' => [['has_more' => 'false']],
    'string completeness' => [['complete' => 'true']],
    'contradictory cursor' => [['next_cursor' => 'more', 'has_more' => false, 'complete' => false]],
]);
