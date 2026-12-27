<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Data\SiteStatus;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\CreateSite;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\ReinstateSite;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\RejectSite;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\SuspendSite;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\UpdateSite;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\VerifySite;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

describe('site lifecycle actions', function (): void {
    test('validates normalized domain uniqueness and catalog URL storage length', function (): void {
        $site = AffiliateSite::factory()->create(['domain' => 'merchant.example']);

        expect(fn () => DB::transaction(fn () => app(CreateSite::class)->execute([
            'name' => 'Duplicate',
            'domain' => ' MERCHANT.EXAMPLE ',
        ])))->toThrow(UniqueConstraintViolationException::class);

        expect(AffiliateSite::query()->where('domain', 'merchant.example')->count())->toBe(1);

        expect(fn () => app(UpdateSite::class)->execute($site, [
            'name' => $site->name,
            'domain' => $site->domain,
            'catalog_url' => 'https://merchant.example/' . str_repeat('a', 255),
        ]))->toThrow(ValidationException::class);
    });

    test('rejects an explicit null status and keeps unverified sites unstamped', function (): void {
        $site = app(CreateSite::class)->execute([
            'name' => 'Pending merchant',
            'domain' => 'pending.example',
            'verified_at' => '2025-01-01',
        ]);

        expect($site->verified_at)->toBeNull();

        $data = ['name' => $site->name, 'domain' => $site->domain];
        $updated = app(UpdateSite::class)->execute($site, $data + ['verified_at' => '2025-01-01']);

        expect($updated->verified_at)->toBeNull();
        $reset = app(UpdateSite::class)->execute($site, $data + ['status' => null]);

        expect($reset->status)->toBe(SiteStatus::Pending);
    });

    test('verifies a pending site and stamps verified_at', function (): void {
        $site = AffiliateSite::factory()->pending()->create();

        $verified = app(VerifySite::class)->execute($site);

        expect($verified->status)->toBe(SiteStatus::Verified)
            ->and($verified->verified_at)->not->toBeNull()
            ->and($verified->isVerified())->toBeTrue();
    });

    test('rejects a pending site', function (): void {
        $site = AffiliateSite::factory()->pending()->create();

        $rejected = app(RejectSite::class)->execute($site);

        expect($rejected->status)->toBe(SiteStatus::Rejected);
    });

    test('suspends and reinstates a verified site', function (): void {
        $site = AffiliateSite::factory()->verified()->create();

        $suspended = app(SuspendSite::class)->execute($site);

        expect($suspended->status)->toBe(SiteStatus::Suspended)
            ->and($suspended->verified_at)->not->toBeNull();

        $reinstated = app(ReinstateSite::class)->execute($suspended);

        expect($reinstated->status)->toBe(SiteStatus::Verified)
            ->and($reinstated->isVerified())->toBeTrue();
    });

    test('refuses transitions from the wrong state', function (): void {
        $verified = AffiliateSite::factory()->verified()->create();
        $pending = AffiliateSite::factory()->pending()->create();

        expect(fn () => app(VerifySite::class)->execute($verified))->not->toThrow(RuntimeException::class);
        expect(fn () => app(RejectSite::class)->execute($verified))->toThrow(RuntimeException::class);
        expect(fn () => app(SuspendSite::class)->execute($pending))->toThrow(RuntimeException::class);
        expect(fn () => app(ReinstateSite::class)->execute($pending))->toThrow(RuntimeException::class);
    });

    test('owner-scoped transitions require the site owner context', function (): void {
        config(['affiliate-network.owner.enabled' => true]);

        $owner = User::factory()->create();
        $other = User::factory()->create();

        $site = OwnerContext::withOwner($owner, fn (): AffiliateSite => AffiliateSite::factory()
            ->pending()
            ->forOwner($owner)
            ->create());

        $verified = OwnerContext::withOwner($owner, fn (): AffiliateSite => app(VerifySite::class)->execute($site));

        expect($verified->status)->toBe(SiteStatus::Verified);

        expect(fn () => OwnerContext::withOwner($other, fn (): AffiliateSite => app(SuspendSite::class)->execute($verified)))
            ->toThrow(ModelNotFoundException::class);
    });
});

it('does not report a successful prepaid balance adjustment when the native update is vetoed', function (): void {
    config(['affiliate-network.owner.enabled' => true]);

    $merchant = User::factory()->create();
    $site = OwnerContext::withOwner($merchant, fn (): AffiliateSite => AffiliateSite::factory()
        ->forOwner($merchant)
        ->create(['prepaid_balance_minor' => 1000]));

    $api = app(SitesApi::class);

    expect($api->adjustPrepaidBalance($site->id, 500))->toBe(1500);

    AffiliateSite::saving(static fn (): bool => false);

    expect(fn (): int => $api->adjustPrepaidBalance($site->id, 250))
        ->toThrow(RuntimeException::class, 'Merchant prepaid balance update was cancelled.');

    expect(OwnerContext::withOwner($merchant, fn (): ?int => $site->fresh()->prepaid_balance_minor))->toBe(1500);
});

it('requires fresh verification after a suspended site changes domain', function (): void {
    $site = AffiliateSite::factory()->verified()->create(['domain' => 'original.example', 'verification_method' => 'dns']);
    $suspended = app(SuspendSite::class)->execute($site);
    $updated = app(UpdateSite::class)->execute($suspended, ['name' => $site->name, 'domain' => 'replacement.example']);

    expect($updated->status)->toBe(SiteStatus::Suspended)
        ->and($updated->verified_at)->toBeNull()
        ->and($updated->verification_method)->toBeNull()
        ->and($updated->verification_token)->not->toBe($suspended->verification_token)
        ->and(app(ReinstateSite::class)->execute($updated)->status)->toBe(SiteStatus::Pending);
});

it('keeps lifecycle attributes out of ordinary site updates', function (): void {
    $site = AffiliateSite::factory()->create(['status' => SiteStatus::Pending, 'verified_at' => null, 'verification_method' => null]);
    $updated = app(UpdateSite::class)->execute($site, [
        'name' => 'Renamed',
        'domain' => $site->domain,
        'status' => SiteStatus::Verified,
        'verified_at' => now(),
        'verification_method' => 'dns',
    ]);

    expect($updated->name)->toBe('Renamed')
        ->and($updated->status)->toBe(SiteStatus::Pending)
        ->and($updated->verified_at)->toBeNull()
        ->and($updated->verification_method)->toBeNull();
});
