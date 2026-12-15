<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Data\NetworkAffiliate;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\RecordLinkCounters;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\SynchronizeLinkClicks;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Links\Actions\RecordLinkClick;
use AIArmada\Links\Models\Link;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

describe('AffiliateOfferLink Model', function (): void {
    beforeEach(function (): void {
        $this->site = AffiliateSite::factory()->verified()->create();
        $this->offer = AffiliateOffer::factory()->forSite($this->site)->create();
        $this->affiliate = Affiliate::create([
            'code' => 'AFF' . uniqid(),
            'name' => 'Test Affiliate',
            'status' => 'active',
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);
    });

    describe('basic operations', function (): void {
        test('can create link', function (): void {
            $link = AffiliateOfferLink::factory()
                ->forOffer($this->offer)
                ->forAffiliateId((string) $this->affiliate->getKey())
                ->withTarget('https://example.com/product')
                ->create(['metadata' => ['campaign' => 'summer_sale']]);

            expect($link->id)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/');
            $link->refresh();
            expect($link->metadata)->toBe(['campaign' => 'summer_sale']);
            expect($link->offer)->toBeInstanceOf(AffiliateOffer::class);
            expect($link->offer->id)->toBe($this->offer->id);
            expect($link->link)->toBeInstanceOf(Link::class);
            expect($link->link->id)->toBe($link->link_id);
            expect($link->offer_id)->toBe($this->offer->id);
            expect($link->affiliate_id)->toBe($this->affiliate->id);
            expect($link->link->destination_url)->toBe('https://example.com/product');
        });
    });

    describe('tracked link', function (): void {
        test('factory mints a public backing link with attribution parameters', function (): void {
            config(['affiliate-network.links.parameter' => 'anl']);

            $link = AffiliateOfferLink::factory()
                ->forOffer($this->offer)
                ->forAffiliateId((string) $this->affiliate->getKey())
                ->withSlug('offer-slug-1')
                ->create();

            expect($link->link)->toBeInstanceOf(Link::class)
                ->and($link->trackedSlug())->toBe('offer-slug-1')
                ->and($link->link->slug)->toBe('offer-slug-1')
                ->and($link->link->require_signature)->toBeFalse()
                ->and($link->link->subject_type)->toBe($link->getMorphClass())
                ->and($link->link->subject_id)->toBe((string) $link->getKey())
                ->and($link->link->parameters['anl'])->toBe('offer-slug-1');
        });
    });

    describe('click tracking', function (): void {
        test('persisted human clicks project once despite duplicate delivery', function (): void {
            $link = AffiliateOfferLink::factory()
                ->forOffer($this->offer)
                ->forAffiliateId((string) $this->affiliate->getKey())
                ->create();
            $tracked = $link->link;
            $project = app(SynchronizeLinkClicks::class);

            $project->execute($tracked->id, $link->getMorphClass(), $link->id, (string) Str::uuid());
            expect($link->fresh()->clicks)->toBe(0);

            $click = RecordLinkClick::run($tracked, ['user_agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36']);
            $project->execute($tracked->id, $link->getMorphClass(), $link->id, $click->id);
            $project->execute($tracked->id, $link->getMorphClass(), $link->id, $click->id);
            expect($link->fresh()->clicks)->toBe(1);

            RecordLinkClick::run($tracked, ['user_agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36']);
            $project->execute($tracked->id, $link->getMorphClass(), $link->id, $click->id);
            expect($link->fresh()->clicks)->toBe(2);
        });
    });

    describe('conversion tracking', function (): void {
        test('recordConversion increases conversions and revenue', function (): void {
            $link = AffiliateOfferLink::factory()
                ->forOffer($this->offer)
                ->forAffiliateId((string) $this->affiliate->getKey())
                ->withStats(100, 5, 25000)
                ->create();

            app(RecordLinkCounters::class)->execute((string) $link->getKey(), 5000, 1);

            $fresh = $link->fresh();
            expect($fresh->conversions)->toBe(6);
            expect($fresh->revenue)->toBe(30000);
        });
    });

    describe('expiration', function (): void {
        test('isExpired returns true when expires_at is in past', function (): void {
            $link = AffiliateOfferLink::factory()
                ->forOffer($this->offer)
                ->forAffiliateId((string) $this->affiliate->getKey())
                ->expired()
                ->create();

            expect($link->isExpired())->toBeTrue();
        });

        test('isExpired returns false when expires_at is in future', function (): void {
            $link = AffiliateOfferLink::factory()
                ->forOffer($this->offer)
                ->forAffiliateId((string) $this->affiliate->getKey())
                ->expiresAt(now()->addDays(30))
                ->create();

            expect($link->isExpired())->toBeFalse();
            expect($link->link()->withoutOwnerScope()->first()->expires_at)->toBeInstanceOf(CarbonImmutable::class);
        });

        test('isExpired returns false when expires_at is null', function (): void {
            $link = AffiliateOfferLink::factory()
                ->forOffer($this->offer)
                ->forAffiliateId((string) $this->affiliate->getKey())
                ->create();

            expect($link->isExpired())->toBeFalse();
        });
    });

    describe('relationships', function (): void {

        test('resolves affiliate through the identity contract', function (): void {
            $link = AffiliateOfferLink::factory()
                ->forOffer($this->offer)
                ->forAffiliateId((string) $this->affiliate->getKey())
                ->create();

            $identity = app(AffiliateIdentityResolver::class)->find($link->affiliate_id);

            expect($identity)->toBeInstanceOf(NetworkAffiliate::class)
                ->and($identity?->id)->toBe($this->affiliate->id)
                ->and(method_exists($link, 'affiliate'))->toBeFalse();
        });

        test('belongs to site', function (): void {
            $link = AffiliateOfferLink::factory()
                ->forOffer($this->offer)
                ->forAffiliateId((string) $this->affiliate->getKey())
                ->forSite($this->site)
                ->create();

            expect($link->site)->toBeInstanceOf(AffiliateSite::class);
            expect($link->site->id)->toBe($this->site->id);
        });
    });

    describe('casts', function (): void {
        test('clicks conversions revenue are integers', function (): void {
            $link = AffiliateOfferLink::factory()
                ->forOffer($this->offer)
                ->forAffiliateId((string) $this->affiliate->getKey())
                ->withStats(100, 10, 50000)
                ->create();

            expect($link->clicks)->toBeInt();
            expect($link->conversions)->toBeInt();
            expect($link->revenue)->toBeInt();
        });

        test('is_active is boolean', function (): void {
            $link = AffiliateOfferLink::factory()
                ->forOffer($this->offer)
                ->forAffiliateId((string) $this->affiliate->getKey())
                ->active()
                ->create();

            expect($link->is_active)->toBeTrue();
            expect($link->is_active)->toBeBool();
        });
    });
});
