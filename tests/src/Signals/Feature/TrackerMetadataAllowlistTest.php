<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use Carbon\CarbonImmutable;

uses(SignalsTestCase::class);

beforeEach(function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
});

it('persists inline tracker metadata under the default allowlist while stripping PII and unallowlisted props', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Inline Metadata', 'slug' => 'inline-metadata', 'currency' => 'MYR']);
    $token = app(ManageSignalConsent::class)->grant($property->id, 'subject-inline', ['analytics'], CarbonImmutable::now()->addDay());

    $this->postJson('/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [[
            'event_name' => 'custom.inline.clicked',
            'event_category' => 'interaction',
            'idempotency_key' => 'inline-meta-1',
            'consent_token' => $token,
            'path' => '/catalog',
            'properties' => [
                'surface' => 'public',
                'page' => '/catalog?ref=ignored#frag',
                'client_origin' => 'web',
                'client_origin_source' => 'browser_tracker',
                'client_platform' => 'macos',
                'client_family' => 'desktop',
                'client_transport' => 'web',
                'component' => 'product-card',
                'control' => 'cta-button',
                'label' => 'View Details',
                'entity_type' => 'product',
                'entity_id' => 'prod-42',
                'href' => 'https://example.test/products/widget?ref=ignored#top',
                'field_name' => 'sort_order',
                'field_type' => 'select',
                'email' => 'private@example.test',
                'phone' => '+60123456789',
                'field_value' => 'secret-input',
                'custom_host_prop' => 'not-allowlisted',
            ],
        ]],
    ])->assertAccepted()
        ->assertJsonPath('receipts.0.status', 'pending');

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1);

    $properties = SignalEvent::query()->sole()->properties;

    expect($properties)->toEqual([
        'surface' => 'public',
        'page' => '/catalog',
        'client_origin' => 'web',
        'client_origin_source' => 'browser_tracker',
        'client_platform' => 'macos',
        'client_family' => 'desktop',
        'client_transport' => 'web',
        'component' => 'product-card',
        'control' => 'cta-button',
        'label' => 'View Details',
        'entity_type' => 'product',
        'entity_id' => 'prod-42',
        'href' => 'https://example.test/products/widget',
        'field_name' => 'sort_order',
        'field_type' => 'select',
    ]);
});

it('persists interaction-rule tracker metadata under the default allowlist while stripping PII and unallowlisted props', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Rule Metadata', 'slug' => 'rule-metadata', 'currency' => 'MYR']);
    $token = app(ManageSignalConsent::class)->grant($property->id, 'subject-rule', ['analytics'], CarbonImmutable::now()->addDay());

    $this->postJson('/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [[
            'event_name' => 'custom.interaction.triggered',
            'event_category' => 'engagement',
            'idempotency_key' => 'rule-meta-1',
            'consent_token' => $token,
            'path' => '/guide',
            'properties' => [
                'interaction_rule_id' => 'rule-123',
                'interaction_rule_slug' => 'faq-toggle',
                'interaction_rule_name' => 'FAQ Accordion Toggle',
                'interaction_trigger_type' => 'accordion',
                'interaction_selector' => 'details.faq > summary',
                'element_tag' => 'a',
                'element_id' => 'faq-link',
                'element_class' => 'faq-trigger active',
                'element_href' => 'https://example.test/docs/guide?ref=ignored#section',
                'action' => 'accordion_toggle',
                'accordion_state' => 'open',
                'media_current_time' => 12.5,
                'media_duration' => 120,
                'email' => 'private@example.test',
                'phone' => '+60123456789',
                'field_value' => 'secret-input',
                'custom_host_prop' => 'not-allowlisted',
            ],
        ]],
    ])->assertAccepted()
        ->assertJsonPath('receipts.0.status', 'pending');

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1);

    $properties = SignalEvent::query()->sole()->properties;

    expect($properties)->toEqual([
        'interaction_rule_id' => 'rule-123',
        'interaction_rule_slug' => 'faq-toggle',
        'interaction_rule_name' => 'FAQ Accordion Toggle',
        'interaction_trigger_type' => 'accordion',
        'interaction_selector' => 'details.faq > summary',
        'element_tag' => 'a',
        'element_id' => 'faq-link',
        'element_class' => 'faq-trigger active',
        'element_href' => 'https://example.test/docs/guide',
        'action' => 'accordion_toggle',
        'accordion_state' => 'open',
        'media_current_time' => 12.5,
        'media_duration' => 120,
    ]);
});
