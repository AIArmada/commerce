<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Contracts\CatalogReader;
use AIArmada\AffiliateNetwork\Data\CreativeType;
use AIArmada\AffiliateNetwork\Drivers\RemoteCatalogHttpDriver;
use AIArmada\AffiliateNetwork\Exceptions\OfferNotFoundException;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\AssignOfferCoupon;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\CreateCreativeLink;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\CreateOfferLink;
use AIArmada\AffiliateNetwork\Features\Attribution\Extensions\OfferLinkGate;
use AIArmada\AffiliateNetwork\Features\Attribution\Queries\CreativePayloadQuery;
use AIArmada\AffiliateNetwork\Features\Attribution\Queries\ResolveOfferCouponQuery;
use AIArmada\AffiliateNetwork\Features\Attribution\Queries\ResolveOfferLinkQuery;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\PublishOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\SyncOfferCreatives;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\SyncSiteOffers;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\UpdateOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOfferCreative;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\ConfirmConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\FulfillConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Listeners\RecordProvisionalNetworkConversion;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\AffiliateNetwork\Platform\AttributionCookie;
use AIArmada\Affiliates\Enums\CommissionRuleType;
use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Enums\ProgramVisibility;
use AIArmada\Affiliates\Features\Attribution\Extensions\AffiliateLinkGate;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Programs\Api\MerchantCatalog;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramCreative;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\PublicHttpUrlGuard;
use AIArmada\Links\Actions\GenerateLinkUrl;
use AIArmada\Links\Actions\RecordLinkClick;
use AIArmada\Links\Data\LinkGateContext;
use AIArmada\Links\Events\LinkClicked;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaLibraryServiceProvider;

beforeEach(function (): void {
    app()->register(MediaLibraryServiceProvider::class);
    if (! Schema::hasTable('media')) {
        (require base_path('vendor/spatie/laravel-medialibrary/database/migrations/create_media_table.php.stub'))->up();
    }
    Storage::fake('public');
    $this->affiliate = createTestAffiliate();
    $this->site = AffiliateSite::factory()->verified()->create(['domain' => 'merchant.example']);
    $this->program = AffiliateProgram::create([
        'name' => 'Creative program', 'slug' => 'creative-program',
        'status' => ProgramStatus::Active, 'visibility' => ProgramVisibility::Public,
        'requires_approval' => false, 'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => 1000,
    ]);
    AffiliateProgramMembership::create([
        'program_id' => $this->program->getKey(),
        'affiliate_id' => $this->affiliate->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => now()->subMinutes(2),
        'approved_at' => now()->subMinute(),
    ]);
    AffiliateCommissionRule::create([
        'program_id' => $this->program->id, 'name' => 'Products',
        'rule_type' => CommissionRuleType::Product, 'priority' => 90,
        'conditions' => ['product_id' => ['in' => ['one', 'two']]],
        'commission_type' => 'percentage', 'commission_value' => 1200, 'is_active' => true,
    ]);
    $this->creative = AffiliateProgramCreative::create([
        'program_id' => $this->program->id, 'type' => 'image', 'name' => 'Hero',
        'destination_url' => 'https://merchant.example/hero', 'tracking_code' => 'hero',
    ]);
    $this->creative->addMedia(UploadedFile::fake()->image('hero.png'))->toMediaCollection('creative_asset');
    $this->importer = app(SyncSiteOffers::class);
});

test('catalog emits raw program assets without affiliate embeds or general creatives', function (): void {
    AffiliateProgramCreative::create(['type' => 'text_link', 'name' => 'General', 'tracking_code' => 'general']);
    $text = AffiliateProgramCreative::create([
        'program_id' => $this->program->id, 'type' => 'text_link', 'name' => 'Text', 'tracking_code' => 'text',
    ]);
    $before = [AffiliateAttribution::count(), AffiliateConversion::count()];
    $snapshot = app(MerchantCatalog::class)->previewById((string) $this->program->getKey())->payload;
    expect([AffiliateAttribution::count(), AffiliateConversion::count()])->toBe($before);
    $creatives = collect($snapshot['creatives'])->keyBy('id');
    expect($snapshot['version'])->toBe('v2')
        ->and($creatives)->toHaveCount(2)
        ->and($creatives[$this->creative->id]['asset_url'])->toBe($this->creative->getAssetUrl())
        ->and($creatives[$text->id]['asset_url'])->toBeNull()
        ->and($creatives[$this->creative->id])->not->toHaveKey('html_code');
});

test('mirrors assets to every subject and reconciles edits and deletion without touching manual rows or rates', function (): void {
    expect($this->importer->execute($this->site->toRecord(), $this->program->id)['created'])->toBe(2);
    $offer = AffiliateOffer::firstOrFail();
    $mirrored = $offer->creatives()->firstOrFail();
    $mirrored->update(['is_active' => false, 'sort_order' => 17]);
    $manual = $offer->creatives()->create(['type' => 'text', 'name' => 'Manual']);
    $checksum = $offer->source_checksum;
    expect(AffiliateOfferCreative::where('external_creative_id', $this->creative->id)->count())->toBe(2)
        ->and($mirrored->source_asset_url)->toBe($this->creative->getAssetUrl())
        ->and($mirrored->type)->toBe(CreativeType::Image);
    expect($this->importer->execute($this->site->toRecord(), $this->program->id)['skipped'])->toBe(2);
    $this->creative->update(['name' => 'New hero', 'type' => 'document']);
    expect($this->importer->execute($this->site->toRecord(), $this->program->id)['updated'])->toBe(2);
    expect($mirrored->fresh()->name)->toBe('New hero')
        ->and($mirrored->fresh()->type)->toBe(CreativeType::Document)
        ->and($mirrored->fresh()->is_active)->toBeFalse()
        ->and($mirrored->fresh()->sort_order)->toBe(17)
        ->and($offer->fresh()->source_checksum)->toBe($checksum)
        ->and($offer->fresh()->rate_base_bp)->toBe(1200);
    $this->creative->delete();
    expect($this->importer->execute($this->site->toRecord(), $this->program->id)['updated'])->toBe(2);
    expect(AffiliateOfferCreative::whereNotNull('external_creative_id')->count())->toBe(0)
        ->and($manual->fresh())->not->toBeNull();
});

test('malformed creative snapshots fail subjects atomically and preserve the last good mirror', function (): void {
    $this->importer->execute($this->site->toRecord(), $this->program->id);
    $before = AffiliateOffer::firstOrFail()->creatives_checksum;
    $this->creative->update(['type' => 'unsupported']);
    $result = $this->importer->execute($this->site->toRecord(), $this->program->id);
    expect($result['failed'])->toBe(2)
        ->and($this->site->fresh()->sync_status->value)->toBe('partial')
        ->and(AffiliateOfferCreative::where('type', CreativeType::Image)->count())->toBe(2)
        ->and(AffiliateOffer::firstOrFail()->creatives_checksum)->toBe($before);
});

test('managed creative links use one canonical affiliate tracking link and the creative destination', function (): void {
    $this->importer->execute($this->site->toRecord(), $this->program->id);
    $offer = AffiliateOffer::firstOrFail();
    $offer->update(['requires_approval' => false]);
    $offer = app(PublishOffer::class)->execute($offer);
    $creative = $offer->creatives()->firstOrFail();
    $link = app(CreateCreativeLink::class)->execute((string) $creative->getKey(), (string) $this->affiliate->getKey());
    $url = GenerateLinkUrl::run($link->link);
    $canonical = AffiliateLink::query()->sole();
    $context = new LinkGateContext((string) $link->link->getKey(), $link->link->slug, $link->link->subject_type, $link->link->subject_id);
    expect($canonical->getKey())->toBe($link->canonical_tracking_link_id)
        ->and($canonical->program_id)->toBe($this->program->getKey())
        ->and($canonical->external_referral_parameter)->toBe('anl')
        ->and($link->link->subject_id)->toBe($canonical->getKey())
        ->and($link->link->parameters)->not->toHaveKey('aff_link')
        ->and(app(AffiliateLinkGate::class)->blockedReason($context))->toBeNull()
        ->and($url)->toContain('/go/')
        ->and($url)->not->toContain('signature=')
        ->and($link->link->destination_url)->toBe('https://merchant.example/hero')
        ->and($link->link->parameters)->toHaveKey('anl')
        ->and(app(CreativePayloadQuery::class)->execute((string) $creative->getKey(), (string) $link->getKey())['tracking_url'])->toBe($url)
        ->and(app(CreativePayloadQuery::class)->execute((string) $creative->getKey(), (string) $link->getKey())['embed_code'])->toContain(htmlspecialchars($url, ENT_QUOTES, 'UTF-8'));
    config(['links.features.tracking.bots.count' => true]);
    $click = RecordLinkClick::run($link->link, ['user_agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36']);
    RecordLinkClick::run($link->link, ['user_agent' => 'Googlebot/2.1 (+http://www.google.com/bot.html)']);
    event(new LinkClicked($link->link, $click));
    event(new LinkClicked($link->link, $click));

    expect($canonical->fresh()->clicks)->toBe(1)
        ->and($link->fresh()->clicks)->toBe(1)
        ->and($link->link->fresh()->human_clicks)->toBe(1)
        ->and($link->link->fresh()->counted_clicks)->toBe(2);

    $creative->update(['is_active' => false]);
    expect(fn () => app(CreateCreativeLink::class)->execute((string) $creative->getKey(), (string) $this->affiliate->getKey()))->toThrow(RuntimeException::class);
});

test('canonical promotion identity is persisted in the native conversion ledger', function (): void {
    $this->importer->execute($this->site->toRecord(), $this->program->id);
    $offer = AffiliateOffer::firstOrFail();
    $offer->update(['requires_approval' => false]);
    $offer = app(PublishOffer::class)->execute($offer);
    $affiliateId = (string) $this->affiliate->getKey();
    $link = app(CreateOfferLink::class)->execute((string) $offer->getKey(), $affiliateId);
    config(['affiliate-network.checkout.enabled' => true]);
    $click = RecordLinkClick::run($link->link, ['user_agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36']);
    $order = Order::factory()->paid()->create([
        'order_number' => 'CANONICAL-PROMOTION',
        'grand_total' => 10000,
        'currency' => $offer->currency,
        'metadata' => ['network_attribution' => AttributionCookie::sign([
            'link_code' => (string) $link->trackedSlug(),
            'affiliate_id' => $affiliateId,
            'offer_id' => $offer->id,
            'site_id' => $this->site->id,
            'click_id' => $click->id,
            'clicked_at' => CarbonImmutable::instance($click->occurred_at)->toIso8601String(),
        ])],
    ]);
    app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));
    $posting = NetworkConversionLeg::query()->sole();
    $metadata = $order->fresh()->metadata;
    $metadata['engine_touch_at'] = null;
    $metadata['attribution_winner'] = 'network';
    $metadata['attribution_decision_reason'] = 'engine_unattributed';
    $order->update(['metadata' => $metadata]);
    $posting = app(ConfirmConversionLeg::class)->execute($posting);

    expect($posting->canonical_tracking_link_id)->toBe($link->canonical_tracking_link_id);
    app(FulfillConversionLeg::class)->execute((string) $posting->getKey());
    $conversion = AffiliateConversion::query()->where('external_reference', 'CANONICAL-PROMOTION')->sole();

    expect($conversion->affiliate_link_id)->toBe($link->canonical_tracking_link_id)
        ->and($conversion->affiliate_program_id)->toBe($this->program->getKey());

    app(FulfillConversionLeg::class)->execute((string) $posting->getKey());
    expect(AffiliateConversion::query()->where('external_reference', 'CANONICAL-PROMOTION')->count())->toBe(1)
        ->and(AffiliateLink::query()->findOrFail($link->canonical_tracking_link_id)->conversions)->toBe(1);
});

test('revoking managed program membership blocks existing promotion links and coupons', function (): void {
    $this->importer->execute($this->site->toRecord(), $this->program->id);
    $offer = AffiliateOffer::firstOrFail();
    $offer->update(['requires_approval' => false]);
    $offer = app(PublishOffer::class)->execute($offer);
    $affiliateId = (string) $this->affiliate->getKey();
    $link = app(CreateOfferLink::class)->execute((string) $offer->getKey(), $affiliateId);
    $coupon = app(AssignOfferCoupon::class)->execute((string) $offer->getKey(), $affiliateId, 'MEMBER');
    $tracked = $link->link;
    $context = new LinkGateContext((string) $tracked->getKey(), $tracked->slug, $tracked->subject_type, $tracked->subject_id);

    expect(app(OfferLinkGate::class)->blockedReason($context))->toBeNull()
        ->and(app(ResolveOfferLinkQuery::class)->bySlugUnscoped($tracked->slug, true))->not->toBeNull()
        ->and(app(ResolveOfferCouponQuery::class)->forSite($coupon->site_id, $coupon->code))->not->toBeNull();

    AffiliateProgramMembership::query()->where('program_id', $this->program->getKey())
        ->where('affiliate_id', $affiliateId)->update(['status' => MembershipStatus::Suspended]);

    expect(app(OfferLinkGate::class)->blockedReason($context))->toBe('not_approved')
        ->and(app(ResolveOfferLinkQuery::class)->bySlugUnscoped($tracked->slug, true))->toBeNull()
        ->and(app(ResolveOfferCouponQuery::class)->forSite($coupon->site_id, $coupon->code))->toBeNull();
});

test('a creative write failure rolls back offer rates and sync markers', function (): void {
    $this->importer->execute($this->site->toRecord(), $this->program->id);
    $offer = AffiliateOffer::firstOrFail();
    $this->creative->update(['name' => 'Fail saving']);
    AffiliateCommissionRule::query()->update(['commission_value' => 2200]);
    AffiliateOfferCreative::saving(function (): void {
        throw new RuntimeException('Storage unavailable');
    });
    expect($this->importer->execute($this->site->toRecord(), $this->program->id)['failed'])->toBe(2)
        ->and($offer->fresh()->rate_base_bp)->toBe(1200)
        ->and($offer->fresh()->source_checksum)->toBe($offer->source_checksum)
        ->and($offer->fresh()->creatives_checksum)->toBe($offer->creatives_checksum)
        ->and($offer->creatives()->firstOrFail()->name)->toBe('Hero');
});

test('manual media is replaced and cleaned up when its offer is deleted', function (): void {
    $offer = AffiliateOffer::factory()->forSite($this->site)->create();
    $creative = $offer->creatives()->create(['type' => 'banner', 'name' => 'Manual']);
    expect($creative->getAssetUrl())->toBeNull();
    $first = $creative->addMedia(UploadedFile::fake()->image('first.png'))->toMediaCollection('creative_asset');
    $firstPath = $first->getPathRelativeToRoot();
    $creative->refresh();
    $second = $creative->addMedia(UploadedFile::fake()->image('second.png'))->toMediaCollection('creative_asset');
    Storage::disk('public')->assertMissing($firstPath);
    expect($creative->fresh()->getAssetUrl())->toBe($second->getFullUrl());
    $offer->delete();
    Storage::disk('public')->assertMissing($second->getPathRelativeToRoot());
    expect($creative->fresh())->toBeNull();
});

test('program visibility and cross-owner creative reads and writes fail closed', function (): void {
    $this->program->update(['visibility' => ProgramVisibility::Private]);
    expect(fn () => $this->importer->execute($this->site->toRecord(), $this->program->id))
        ->toThrow(OfferNotFoundException::class);
    config(['affiliate-network.owner.enabled' => true, 'affiliates.owner.enabled' => true]);
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();
    $site = OwnerContext::withOwner(
        $ownerA,
        fn () => AffiliateSite::factory()->forOwner($ownerA)->verified()->create()
    );
    $offer = OwnerContext::withOwner(
        $ownerA,
        fn () => AffiliateOffer::factory()->forSite($site)->create()
    );
    $creative = OwnerContext::withOwner(
        $ownerA,
        fn () => $offer->creatives()->create(['name' => 'Owner A', 'type' => 'text'])
    );
    OwnerContext::withOwner($ownerB, function () use ($offer, $creative): void {
        expect(AffiliateOfferCreative::find($creative->id))->toBeNull()
            ->and(fn () => app(SyncOfferCreatives::class)->execute($offer, []))
            ->toThrow(ModelNotFoundException::class);
    });
    expect(fn () => $this->importer->execute($site->toRecord(), $this->program->id))
        ->toThrow(OfferNotFoundException::class);
});

test('file-less text links and documents mirror without losing types and canonical rate updates preserve creatives', function (): void {
    $text = AffiliateProgramCreative::query()->create(['program_id' => $this->program->id, 'type' => 'text_link', 'name' => 'Text', 'tracking_code' => 'text']);
    AffiliateProgramCreative::query()->create(['program_id' => $this->program->id, 'type' => 'document', 'name' => 'Document', 'tracking_code' => 'doc']);
    $this->importer->execute($this->site->toRecord(), $this->program->id);
    $offer = AffiliateOffer::firstOrFail();
    expect($offer->creatives()->where('external_creative_id', $text->id)->firstOrFail()->type)->toBe(CreativeType::Text)
        ->and($offer->creatives()->where('type', CreativeType::Document)->firstOrFail()->getAssetUrl())->toBeNull();
    expect(fn () => app(UpdateOffer::class)->execute($offer, ['rate_base_bp' => 9000]))
        ->toThrow(ValidationException::class);
    $this->creative->update(['name' => 'Updated hero']);
    AffiliateCommissionRule::query()->update(['commission_value' => 2200]);
    expect($this->importer->execute($this->site->toRecord(), $this->program->id)['updated'])->toBe(2)
        ->and($offer->fresh()->rate_base_bp)->toBe(2200)
        ->and($offer->creatives()->where('external_creative_id', $this->creative->id)->firstOrFail()->name)->toBe('Updated hero');
});

test('remote catalogs mirror public asset URLs without downloading files', function (): void {
    $snapshot = app(MerchantCatalog::class)->previewById((string) $this->program->getKey())->payload;
    $this->site->update(['catalog_url' => 'https://merchant.example/api/affiliates']);
    Http::fake(['*' => Http::response($snapshot)]);
    app()->instance(CatalogReader::class, new RemoteCatalogHttpDriver(
        new PublicHttpUrlGuard(dnsResolver: fn (string $host): array => ['93.184.216.34']),
    ));
    expect($this->importer->execute($this->site->toRecord(), $this->program->id)['created'])->toBe(2)
        ->and(AffiliateOfferCreative::firstOrFail()->source_asset_url)->toBe($this->creative->getAssetUrl());
    Http::assertSentCount(1);
});

test('local creative payloads use the stored media URL and the default destination without deep linking', function (): void {
    $offer = AffiliateOffer::factory()->published()->forSite($this->site)->create([
        'requires_approval' => false,
        'allow_deep_linking' => false,
        'landing_url' => 'https://merchant.example/default',
    ]);
    $creative = $offer->creatives()->create(['type' => CreativeType::Image, 'name' => 'Local image']);
    $media = $creative->addMedia(UploadedFile::fake()->image('local.png'))->toMediaCollection('creative_asset');
    $assetUrl = $media->getFullUrl();

    $link = app(CreateCreativeLink::class)->execute((string) $creative->getKey(), (string) $this->affiliate->getKey());
    $payload = app(CreativePayloadQuery::class)->execute((string) $creative->getKey(), (string) $link->getKey());

    expect($link->link->destination_url)->toBe('https://merchant.example/default')
        ->and($payload['asset_url'])->toBe($assetUrl)
        ->and($payload['embed_code'])->toContain(htmlspecialchars($assetUrl, ENT_QUOTES, 'UTF-8'))
        ->and($payload['embed_code'])->toContain(htmlspecialchars($payload['tracking_url'], ENT_QUOTES, 'UTF-8'));

    $creative->update(['destination_url' => $offer->landing_url]);
    expect(app(CreateCreativeLink::class)->execute((string) $creative->getKey(), (string) $this->affiliate->getKey())->link->destination_url)->toBe($offer->landing_url);

    $creative->update(['destination_url' => 'https://merchant.example/custom']);
    expect(fn () => app(CreateCreativeLink::class)->execute((string) $creative->getKey(), (string) $this->affiliate->getKey()))->toThrow(RuntimeException::class, 'Deep linking is disabled');

    $offer->update(['allow_deep_linking' => true]);
    expect(app(CreateCreativeLink::class)->execute((string) $creative->getKey(), (string) $this->affiliate->getKey())->link->destination_url)->toBe('https://merchant.example/custom');

    $creative->update(['destination_url' => 'https://unverified.example/custom']);
    expect(fn () => app(CreateCreativeLink::class)->execute((string) $creative->getKey(), (string) $this->affiliate->getKey()))->toThrow(RuntimeException::class, 'verified site domain');

    $creative->update(['is_active' => false]);
    expect(fn () => app(CreativePayloadQuery::class)->execute((string) $creative->getKey(), (string) $link->getKey()))->toThrow(RuntimeException::class, 'not active');
});
