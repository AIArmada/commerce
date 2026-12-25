<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalSubject;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotStatus;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalPageSnapshot;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\HeatmapPagePolicy;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

function heatmapPrivacyProperty(string $slug): TrackedProperty
{
    $owner = User::query()->firstOrFail();

    return TrackedProperty::query()->create([
        'name' => 'Heatmap Privacy ' . $slug,
        'slug' => $slug,
        'write_key' => 'heatmap-privacy-key-' . $slug,
        'type' => 'website',
        'timezone' => 'UTC',
        'currency' => 'MYR',
        'is_active' => true,
    ]);
}

it('gates tracker heatmap configuration on feature, pages and resolved experience policy', function (): void {
    $property = heatmapPrivacyProperty('tracker-heatmap');
    config()->set('signals.integrations.browser.auto_inject', false);
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.sampling_percent', 20);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug, 'origin' => 'https://storefront.example', 'path' => '/', 'page_version' => 'home-v1',
    ]]);
    config()->set('signals.features.privacy.purposes', [
        'analytics' => 'anonymous',
        'marketing' => 'required',
        'identity_linkage' => 'required',
        'precise_location' => 'disabled',
        'experience_recording' => 'exempt',
    ]);
    config()->set('signals.features.privacy.browser_signals', [
        'gpc_mode' => 'suppress_implicit',
        'gpc_suppressed_purposes' => ['marketing', 'identity_linkage', 'precise_location', 'experience_recording'],
        'dnt_mode' => 'ignore',
        'dnt_suppressed_purposes' => ['marketing', 'identity_linkage', 'precise_location', 'experience_recording'],
    ]);
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);

    $path = '/heatmap-privacy-render-' . Str::lower(Str::random(8));
    $this->app['router']->middleware('web')->get($path, static fn () => response(Blade::render('<!doctype html><html><body>@signalsTracker</body></html>')));
    $this->app['router']->getRoutes()->refreshNameLookups();

    $content = $this->get($path)->assertOk()->getContent();

    expect($content)->toContain('data-signals-tracker="1"')
        ->and($content)->toContain('data-enable-heatmaps="true"')
        ->and($content)->toContain('data-heatmap-baseline="true"')
        ->and($content)->toContain('data-heatmap-config="')
        ->and($content)->toContain('&quot;sampling_percent&quot;:20')
        ->and($content)->toContain('&quot;path&quot;:&quot;/&quot;')
        ->and($content)->toContain('&quot;page_version&quot;:&quot;home-v1&quot;')
        ->and($content)->toContain('&quot;origin&quot;:&quot;https://storefront.example&quot;');

    $gpcContent = $this->withHeaders(['Sec-GPC' => '1'])->get($path)->assertOk()->getContent();

    expect($gpcContent)->toContain('data-signals-tracker="1"')
        ->and($gpcContent)->toContain('data-enable-heatmaps="false"')
        ->and($gpcContent)->toContain('data-heatmap-baseline="false"')
        ->and($gpcContent)->toContain('data-heatmap-config="');

    $this->flushHeaders();

    $dntContent = $this->withHeaders(['DNT' => '1'])->get($path)->assertOk()->getContent();

    expect($dntContent)->toContain('data-enable-heatmaps="true"')
        ->and($dntContent)->toContain('data-heatmap-baseline="true"')
        ->and($dntContent)->toContain('data-heatmap-config="');

    $this->flushHeaders();

    config()->set('signals.integrations.browser.heatmaps.enabled', false);
    expect($this->get($path)->assertOk()->getContent())
        ->toContain('data-enable-heatmaps="false"')
        ->not->toContain('data-heatmap-config=');

    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.features.privacy.purposes.experience_recording', 'required');

    expect($this->get($path)->assertOk()->getContent())
        ->toContain('data-signals-tracker="1"')
        ->toContain('data-enable-heatmaps="false"')
        ->toContain('data-heatmap-baseline="false"')
        ->toContain('data-heatmap-config=');

    config()->set('signals.features.privacy.purposes.experience_recording', 'disabled');

    expect($this->get($path)->assertOk()->getContent())
        ->toContain('data-enable-heatmaps="false"')
        ->not->toContain('data-heatmap-config=');
});

it('rejects restricted routes, non-canonical paths, untrusted origins, duplicate pages and invalid limits', function (mixed $value): void {
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => 'property',
        'origin' => 'https://storefront.example',
        'path' => '/',
        'page_version' => 'home-v1',
        'path_override' => $value,
    ]]);

    $policy = new HeatmapPagePolicy;

    if (is_string($value) && str_starts_with($value, '/')) {
        config()->set('signals.integrations.browser.heatmaps.pages', [[
            'property' => 'property', 'origin' => 'https://storefront.example', 'path' => $value, 'page_version' => 'home-v1',
        ]]);
        expect(fn () => $policy->configuredPages())->toThrow(InvalidArgumentException::class);

        return;
    }

    expect(fn () => $policy->configuredPages())->not->toThrow(InvalidArgumentException::class);
})->with(['/account', '/checkout', '/payment', '/admin', '/consent', '//evil', '/a/../b', '/a%2Fb', '/a?x=1', '/a#fragment', '/a/', true]);

it('validates registry origins, versions, duplicates and snapshot settings', function (): void {
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    $policy = new HeatmapPagePolicy;

    foreach ([
        [['property' => 'a', 'origin' => 'ftp://storefront.example', 'path' => '/', 'page_version' => 'v1']],
        [['property' => 'a', 'origin' => 'https://user:pass@storefront.example', 'path' => '/', 'page_version' => 'v1']],
        [['property' => 'a', 'origin' => 'https://storefront.example:8443', 'path' => '/', 'page_version' => 'v1']],
        [['property' => 'a', 'origin' => 'https://localhost', 'path' => '/', 'page_version' => 'v1']],
        [['property' => 'a', 'origin' => 'https://storefront.example/path', 'path' => '/', 'page_version' => 'v1']],
        [['property' => 'a', 'origin' => 'https://storefront.example?q=1', 'path' => '/', 'page_version' => 'v1']],
        [['property' => 'a', 'origin' => 'https://storefront.example', 'path' => '/', 'page_version' => 'bad version']],
        [
            ['property' => 'a', 'origin' => 'https://storefront.example', 'path' => '/', 'page_version' => 'v1'],
            ['property' => 'a', 'origin' => 'https://storefront.example', 'path' => '/', 'page_version' => 'v1'],
        ],
    ] as $pages) {
        config()->set('signals.integrations.browser.heatmaps.pages', $pages);
        expect(fn () => $policy->configuredPages())->toThrow(InvalidArgumentException::class);
    }

    config()->set('signals.integrations.browser.heatmaps.pages', []);
    config()->set('signals.integrations.browser.heatmaps.sampling_percent', 0);
    expect(fn () => $policy->samplingPercent())->toThrow(InvalidArgumentException::class);
    config()->set('signals.integrations.browser.heatmaps.sampling_percent', 101);
    expect(fn () => $policy->samplingPercent())->toThrow(InvalidArgumentException::class);
    config()->set('signals.integrations.browser.heatmaps.snapshots.timeout_seconds', 1);
    expect(fn () => $policy->snapshotTimeoutSeconds())->toThrow(InvalidArgumentException::class);
    config()->set('signals.integrations.browser.heatmaps.snapshots.max_bytes', 99999999);
    expect(fn () => $policy->snapshotMaxBytes())->toThrow(InvalidArgumentException::class);
});

it('fails closed for consent-required spatial observations and preserves page snapshots on subject erasure', function (): void {
    $property = heatmapPrivacyProperty('privacy-consent');
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug, 'origin' => 'https://storefront.example', 'path' => '/', 'page_version' => 'home-v1',
    ]]);
    config()->set('signals.features.privacy.purposes', [
        'analytics' => 'required',
        'marketing' => 'required',
        'identity_linkage' => 'required',
        'precise_location' => 'required',
        'experience_recording' => 'required',
    ]);
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    $payload = [
        'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement', 'path' => '/',
        'properties' => [
            'page_version' => 'home-v1', 'viewport_bucket' => 'desktop', 'viewport_width' => 1200, 'viewport_height' => 800,
            'document_width' => 1200, 'document_height' => 1800, 'scroll_x' => 0, 'scroll_y' => 900,
            'x_bp' => 5000, 'y_bp' => 5000, 'view_id' => (string) Str::uuid(), 'rage' => false, 'dead' => false,
        ],
    ];

    expect(fn () => app(IngestSignalEvent::class)->handle($property, $payload, false))->toThrow(SignalConsentDenied::class);

    $token = app(ManageSignalConsent::class)->grant($property->id, 'subject', ['analytics', 'experience_recording'], CarbonImmutable::now()->addDay());
    $subject = app(ManageSignalSubject::class);
    app(IngestSignalEvent::class)->handle($property, [...$payload, 'consent_token' => $token], false);

    $snapshot = SignalPageSnapshot::query()->create([
        'tracked_property_id' => $property->id, 'owner_type' => $property->owner_type, 'owner_id' => $property->owner_id,
        'path' => '/', 'page_version' => 'home-v1', 'viewport_bucket' => 'desktop', 'viewport_width' => 1440, 'viewport_height' => 900,
        'status' => PageSnapshotStatus::Ready, 'requested_at' => CarbonImmutable::now(),
    ]);

    $subject->delete($property->id, 'subject');

    expect(SignalEvent::query()->where('tracked_property_id', $property->id)->count())->toBe(0)
        ->and(SignalPageSnapshot::query()->find($snapshot->id))->not->toBeNull()
        ->and($snapshot->fresh()->status)->toBe(PageSnapshotStatus::Ready);
});

it('fails closed when a configured slug matches tracked properties across owners', function (): void {
    $ownerB = User::query()->create([
        'name' => 'Heatmap Owner B',
        'email' => 'heatmap-owner-b@example.com',
        'password' => 'secret',
    ]);
    $propertyA = heatmapPrivacyProperty('shared-heatmap-slug');
    $propertyB = OwnerContext::withOwner($ownerB, static fn (): TrackedProperty => TrackedProperty::query()->create([
        'name' => 'Heatmap Privacy B shared-heatmap-slug',
        'slug' => 'shared-heatmap-slug',
        'write_key' => 'heatmap-privacy-key-shared-b',
        'type' => 'website',
        'timezone' => 'UTC',
        'currency' => 'MYR',
        'is_active' => true,
    ]));

    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => 'shared-heatmap-slug', 'origin' => 'https://storefront.example', 'path' => '/', 'page_version' => 'home-v1',
    ]]);

    $policy = new HeatmapPagePolicy;

    expect($policy->entriesForProperty($propertyA))->toBe([])
        ->and($policy->entriesForProperty($propertyB))->toBe([])
        ->and($policy->entriesForPropertyReference((string) $propertyA->id, 'shared-heatmap-slug'))->toBe([])
        ->and(fn () => $policy->assertApproved($propertyA, '/', 'home-v1'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $policy->assertApproved($propertyB, '/', 'home-v1'))->toThrow(InvalidArgumentException::class);

    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $propertyA->id, 'origin' => 'https://storefront.example', 'path' => '/', 'page_version' => 'home-v1',
    ]]);

    expect($policy->entriesForProperty($propertyA))->toHaveCount(1)
        ->and($policy->entriesForProperty($propertyB))->toBe([])
        ->and($policy->assertApproved($propertyA, '/', 'home-v1')['origin'])->toBe('https://storefront.example')
        ->and(fn () => $policy->assertApproved($propertyB, '/', 'home-v1'))->toThrow(InvalidArgumentException::class);
});
