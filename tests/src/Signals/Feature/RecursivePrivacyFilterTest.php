<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\IdentifySignalIdentity;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\PrepareSignalEvent;
use AIArmada\Signals\Features\Ingestion\Support\SignalPropertyFilter;

uses(SignalsTestCase::class);

function sig01_filter(): SignalPropertyFilter
{
    return app(SignalPropertyFilter::class);
}

function sig01_property(string $slug): TrackedProperty
{
    return TrackedProperty::query()->create([
        'name' => 'Recursive Privacy ' . $slug,
        'slug' => 'sig01-' . $slug,
        'write_key' => 'sig01-' . $slug,
    ]);
}

/**
 * @return array<string, mixed>
 */
function sig01_wrap_depth(int $depth, mixed $value): array
{
    for ($level = 0; $level < $depth; $level++) {
        $value = ['level_' . $level => $value];
    }

    /** @var array<string, mixed> $value */
    return $value;
}

it('filters blocked keys at every nested map depth while keeping safe siblings', function (): void {
    config()->set('signals.features.privacy.properties.allowlist', ['*']);

    $filtered = sig01_filter()->filter([
        'context' => [
            'email' => 'nested@example.test',
            'phone' => '+60123456789',
            'plan' => 'pro',
            'billing' => [
                'name' => 'Nested Name',
                'metadata' => ['source' => 'audit'],
                'tier' => 'gold',
            ],
        ],
        'cart_id' => 'cart-1',
    ]);

    expect($filtered)->toBe([
        'context' => [
            'plan' => 'pro',
            'billing' => [
                'tier' => 'gold',
            ],
        ],
        'cart_id' => 'cart-1',
    ]);
});

it('filters blocked keys inside lists, preserves list shape, and drops emptied containers', function (): void {
    config()->set('signals.features.privacy.properties.allowlist', ['*']);

    $filtered = sig01_filter()->filter([
        'items' => [
            ['email' => 'first@example.test'],
            ['sku' => 'sku-2', 'name' => 'Second'],
            ['sku' => 'sku-3'],
        ],
        'tags' => ['alpha', 7, null],
        'emptied' => ['email' => 'only@example.test'],
    ]);

    expect($filtered)->toBe([
        'items' => [
            ['sku' => 'sku-2'],
            ['sku' => 'sku-3'],
        ],
        'tags' => ['alpha', 7, null],
    ]);
});

it('gates only top-level keys with the allowlist while filtering descendants recursively', function (): void {
    config()->set('signals.features.privacy.properties.allowlist', ['context', 'cart_id']);

    $filtered = sig01_filter()->filter([
        'context' => [
            'email' => 'nested@example.test',
            'plan' => 'pro',
            'external' => 'kept-when-nested',
        ],
        'cart_id' => 'cart-2',
        'untracked_top_level' => 'dropped',
    ]);

    expect($filtered)->toBe([
        'context' => [
            'plan' => 'pro',
            'external' => 'kept-when-nested',
        ],
        'cart_id' => 'cart-2',
    ]);
});

it('drops subtrees beyond the traversal depth bound without throwing', function (): void {
    config()->set('signals.features.privacy.properties.allowlist', ['*']);

    $withinBounds = sig01_filter()->filter(sig01_wrap_depth(6, [
        'email' => 'within@example.test',
        'marker' => 'within-marker',
    ]));

    $encodedWithin = json_encode($withinBounds, JSON_THROW_ON_ERROR);

    expect($encodedWithin)->toContain('within-marker')
        ->and($encodedWithin)->not->toContain('within@example.test');

    $beyondBounds = sig01_filter()->filter(['keep' => 'kept'] + sig01_wrap_depth(15, [
        'email' => 'beyond@example.test',
        'marker' => 'beyond-marker',
    ]));

    $encodedBeyond = json_encode($beyondBounds, JSON_THROW_ON_ERROR);

    expect($beyondBounds['keep'])->toBe('kept')
        ->and($encodedBeyond)->not->toContain('beyond@example.test')
        ->and($encodedBeyond)->not->toContain('beyond-marker');
});

it('bounds node consumption for very wide payloads without throwing', function (): void {
    config()->set('signals.features.privacy.properties.allowlist', ['*']);

    $entries = [];

    for ($index = 0; $index < 1200; $index++) {
        $entries[] = ['email' => 'node-' . $index . '@example.test', 'sku' => 'sku-' . $index];
    }

    $filtered = sig01_filter()->filter(['keep' => 'kept', 'entries' => $entries]);

    $encoded = json_encode($filtered, JSON_THROW_ON_ERROR);

    expect($filtered['keep'])->toBe('kept')
        ->and($encoded)->not->toContain('@example.test')
        ->and(mb_substr_count($encoded, 'sku-'))->toBeLessThan(1200);
});

it('never persists nested personal information from public identify traits', function (): void {
    sig01_property('identify-traits');
    config()->set('signals.features.privacy.properties.allowlist', ['*']);

    $this->postJson('/api/signals/collect/identify', [
        'write_key' => 'sig01-identify-traits',
        'external_id' => 'customer-nested-traits',
        'traits' => [
            'context' => ['email' => 'nested@example.test', 'plan' => 'pro'],
            'billing' => ['name' => 'Nested Name', 'country' => 'MY'],
            'items' => [['email' => 'row@example.test', 'sku' => 'sku-1']],
            'cart_metadata' => ['cart_id' => 'cart-hidden'],
        ],
    ])->assertAccepted();

    $identity = SignalIdentity::query()->withoutOwnerScope()
        ->where('external_id', 'customer-nested-traits')
        ->firstOrFail();

    $traits = $identity->traits;
    ksort($traits);

    expect($traits)->toBe([
        'billing' => ['country' => 'MY'],
        'context' => ['plan' => 'pro'],
        'items' => [['sku' => 'sku-1']],
    ]);
});

it('never persists nested personal information from public browser events', function (): void {
    sig01_property('browser-props');
    config()->set('signals.features.privacy.properties.allowlist', ['*']);

    $this->postJson('/api/signals/collect/browser-event', [
        'write_key' => 'sig01-browser-props',
        'event_name' => 'custom.recursive',
        'properties' => [
            'context' => ['email' => 'nested@example.test', 'plan' => 'pro'],
            'items' => [['phone' => '+60123456789', 'sku' => 'sku-9']],
            'cart_id' => 'cart-4',
        ],
    ])->assertAccepted();

    $event = SignalEvent::query()->withoutOwnerScope()
        ->where('tracked_property_id', TrackedProperty::query()->withoutOwnerScope()->where('slug', 'sig01-browser-props')->firstOrFail()->id)
        ->where('event_name', 'custom.recursive')
        ->firstOrFail();

    $properties = $event->properties;
    ksort($properties);

    expect($properties)->toBe([
        'cart_id' => 'cart-4',
        'context' => ['plan' => 'pro'],
        'items' => [['sku' => 'sku-9']],
    ]);
});

it('filters nested traits on the direct untrusted identify action', function (): void {
    $property = sig01_property('direct-identify');
    config()->set('signals.features.privacy.properties.allowlist', ['*']);

    $identity = app(IdentifySignalIdentity::class)->handle($property, [
        'external_id' => 'customer-direct-nested',
        'traits' => [
            'customer' => ['customer_email' => 'direct@example.test', 'tier' => 'gold'],
            'tags' => [['last_name' => 'Hidden', 'label' => 'vip']],
        ],
    ]);

    $traits = $identity->fresh()->traits;
    ksort($traits);

    expect($traits)->toBe([
        'customer' => ['tier' => 'gold'],
        'tags' => [['label' => 'vip']],
    ]);
});

it('filters sensitive trusted recorder properties recursively', function (): void {
    $property = sig01_property('trusted-recorder');

    $event = app(IngestSignalEvent::class)->handle($property, [
        'event_name' => 'order.paid',
        'event_category' => 'conversion',
        'properties' => ['context' => ['email' => 'trusted@example.test', 'plan' => 'pro']],
    ], trusted: true);

    expect($event->fresh()->properties)->toEqual([
        'context' => ['plan' => 'pro'],
    ]);
});

it('blocks personal keys regardless of case or separator spelling', function (): void {
    config()->set('signals.features.privacy.properties.allowlist', ['*']);

    expect(sig01_filter()->filter([
        'EMAIL' => 'private@example.test',
        'context' => [
            'customerEmail' => 'private@example.test',
            'first-name' => 'Private',
            'phone' => '123',
            'plan' => 'pro',
        ],
    ]))->toBe(['context' => ['plan' => 'pro']]);
});

it('removes credential keys and strips URL queries and fragments in both trust modes', function (): void {
    $filter = app(SignalPropertyFilter::class);
    config()->set('signals.features.privacy.properties.allowlist', ['*']);

    foreach ([false, true] as $trusted) {
        expect($filter->filter([
            'context' => ['api_key' => 'private', 'password' => 'private', 'form_values' => ['field' => 'private'], 'plan' => 'pro'],
            'url' => 'https://example.test/path?credential=private#private',
        ], $trusted))->toBe(['context' => ['plan' => 'pro'], 'url' => 'https://example.test/path']);
    }

    expect($filter->safeUrl('https://user:password@example.test/path'))->toBeNull()
        ->and($filter->safePath('/path?token=private#private'))->toBe('/path');
});

it('supports custom blocklists, key and value regexes, trusted allowlist enforcement, extra marketing keys, and fails closed on invalid regex', function (): void {
    $filter = sig01_filter();
    config()->set('signals.features.privacy.properties.allowlist', ['*']);
    config()->set('signals.features.privacy.properties.extra_blocked_keys', ['loyalty_number']);
    config()->set('signals.features.privacy.properties.extra_blocked_patterns', ['/\Ainternal_/i']);
    config()->set('signals.features.privacy.properties.value_redaction.extra_blocked_value_patterns', ['/\bMY-\d{4}\b/']);

    $filtered = $filter->filter([
        'loyalty_number' => 'L123',
        'internal_flag' => 'secret',
        'safe_note' => 'code MY-9999 inside',
        'email' => 'core-cannot-be-removed@example.test',
        'plan' => 'pro',
    ]);

    expect($filtered)->toBe(['plan' => 'pro']);

    config()->set('signals.features.privacy.properties.allowlist', ['plan']);
    config()->set('signals.features.privacy.properties.trusted_enforce_allowlist', true);
    expect($filter->filter(['plan' => 'pro', 'unlisted' => 'dropped'], trusted: true))->toBe(['plan' => 'pro']);

    config()->set('signals.features.privacy.properties.trusted_enforce_allowlist', false);
    expect($filter->filter(['plan' => 'pro', 'unlisted' => 'kept'], trusted: true))->toBe(['plan' => 'pro', 'unlisted' => 'kept']);

    config()->set('signals.features.privacy.properties.max_depth', 2);
    expect($filter->filter(['a' => ['b' => ['c' => 'deep'], 'ok' => 'yes']], trusted: true))->toBe(['a' => ['ok' => 'yes']]);

    config()->set('signals.features.privacy.properties.max_depth', 10);
    config()->set('signals.features.privacy.properties.max_nodes', 2);
    expect($filter->filter(['k1' => 'v1', 'k2' => 'v2', 'k3' => 'v3'], trusted: true))->toBe(['k1' => 'v1', 'k2' => 'v2']);

    config()->set('signals.features.privacy.properties.max_nodes', 1000);
    config()->set('signals.features.privacy.properties.extra_blocked_patterns', ['/[invalid']);
    expect($filter->filter(['plan' => 'pro']))->toBeNull();

    config()->set('signals.features.privacy.properties.extra_blocked_patterns', []);
    config()->set('signals.features.privacy.properties.value_redaction.extra_blocked_value_patterns', ['/[invalid']);
    expect($filter->filter(['plan' => 'pro']))->toBeNull();

    config()->set('signals.features.privacy.properties.value_redaction.extra_blocked_value_patterns', []);
    config()->set('signals.features.privacy.properties.extra_marketing_keys', ['partner_ref']);
    expect(PrepareSignalEvent::withoutMarketingTraits([
        'plan' => 'pro',
        'partner_ref' => 'abc',
    ]))->toBe(['plan' => 'pro']);
});
