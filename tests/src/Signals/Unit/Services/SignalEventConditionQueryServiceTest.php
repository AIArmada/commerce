<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\SignalEventConditionMatcher;
use AIArmada\Signals\Features\Ingestion\Queries\SignalEventConditionQueryService;
use AIArmada\Signals\Support\SignalCondition;
use Carbon\CarbonImmutable;

uses(SignalsTestCase::class);

it('supports typed property operators for numeric and string comparisons', function (): void {
    /** @var User $owner */
    $owner = User::query()->create([
        'name' => 'Condition Query Owner',
        'email' => 'condition-query-owner@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Condition Query Property',
        'slug' => 'condition-query-property',
        'write_key' => 'condition-query-key',
    ]);

    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 10:05:00'),
        'event_name' => 'order.paid',
        'event_category' => 'conversion',
        'properties' => [
            'checkout' => [
                'gateway' => 'chip',
                'attempt_count' => 2,
            ],
        ],
        'property_types' => [
            'checkout' => [
                'gateway' => 'string',
                'attempt_count' => 'number',
            ],
        ],
    ]);

    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 10:10:00'),
        'event_name' => 'order.paid',
        'event_category' => 'conversion',
        'properties' => [
            'checkout' => [
                'gateway' => 'stripe',
                'attempt_count' => 1,
            ],
        ],
        'property_types' => [
            'checkout' => [
                'gateway' => 'string',
                'attempt_count' => 'number',
            ],
        ],
    ]);

    $query = app(SignalEventConditionQueryService::class)->apply(
        SignalEvent::query(),
        [
            ['field' => 'properties.checkout.gateway', 'operator' => 'not_equals', 'value' => 'stripe'],
            ['field' => 'properties.checkout.attempt_count', 'operator' => 'greater_than_or_equal', 'value' => '2'],
        ],
    );

    $matchingEvent = $query->firstOrFail();
    $nonMatchingEvent = SignalEvent::query()
        ->where('event_name', 'order.paid')
        ->where($matchingEvent->getKeyName(), '!=', $matchingEvent->getKey())
        ->firstOrFail();
    $matcher = app(SignalEventConditionMatcher::class);
    $conditions = [
        ['field' => 'properties.checkout.gateway', 'operator' => 'not_equals', 'value' => 'stripe'],
        ['field' => 'properties.checkout.attempt_count', 'operator' => 'greater_than_or_equal', 'value' => '2'],
    ];

    expect($query->count())->toBe(1)
        ->and($matchingEvent->properties['checkout']['gateway'] ?? null)->toBe('chip')
        ->and($matcher->matches($matchingEvent, $conditions))->toBeTrue()
        ->and($matcher->matches($nonMatchingEvent, $conditions))->toBeFalse();
});

it('fails closed for numeric property comparisons when stored property types are not numeric', function (): void {
    /** @var User $owner */
    $owner = User::query()->create([
        'name' => 'Condition Type Guard Owner',
        'email' => 'condition-type-guard-owner@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Condition Type Guard Property',
        'slug' => 'condition-type-guard-property',
        'write_key' => 'condition-type-guard-key',
    ]);

    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 11:05:00'),
        'event_name' => 'order.paid',
        'event_category' => 'conversion',
        'properties' => [
            'checkout' => [
                'attempt_count' => '2',
            ],
        ],
        'property_types' => [
            'checkout' => [
                'attempt_count' => 'string',
            ],
        ],
    ]);

    $count = app(SignalEventConditionQueryService::class)
        ->apply(SignalEvent::query(), [
            ['field' => 'properties.checkout.attempt_count', 'operator' => 'greater_than', 'value' => '1'],
        ])
        ->count();

    expect($count)->toBe(0)
        ->and(app(SignalEventConditionMatcher::class)->matches(SignalEvent::query()->firstOrFail(), [
            ['field' => 'properties.checkout.attempt_count', 'operator' => 'greater_than', 'value' => '1'],
        ]))->toBeFalse();
});

it('matches boolean properties consistently in SQL and in-memory evaluation', function (): void {
    $owner = User::factory()->create();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Boolean condition property',
        'slug' => 'boolean-condition-property',
    ]);

    $event = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'occurred_at' => CarbonImmutable::now(),
        'event_name' => 'checkout.started',
        'event_category' => 'interaction',
        'properties' => ['enabled' => true, 'disabled' => false],
        'property_types' => ['enabled' => 'boolean', 'disabled' => 'boolean'],
    ]);

    $conditions = [
        ['field' => 'properties.enabled', 'operator' => 'equals', 'value' => 'true'],
        ['field' => 'properties.disabled', 'operator' => 'equals', 'value' => 'false'],
    ];

    expect(app(SignalEventConditionQueryService::class)->apply(SignalEvent::query(), $conditions)->count())->toBe(1)
        ->and(app(SignalEventConditionMatcher::class)->matches($event, $conditions))->toBeTrue();
});

it('rejects extreme numeric comparisons before database casts and matches valid finite comparisons', function (): void {
    foreach (['1e999999999', '1e-999999999', '1e309', 'not-a-number'] as $value) {
        $condition = ['field' => 'properties.measurement', 'operator' => 'greater_than', 'value' => $value];

        expect(SignalCondition::numericComparisonValueIsValid($condition['field'], $value))->toBeFalse()
            ->and(SignalCondition::matches(['properties' => ['measurement' => 10], 'property_types' => ['measurement' => 'number']], [$condition]))->toBeFalse()
            ->and(app(SignalEventConditionQueryService::class)->apply(SignalEvent::query(), [$condition])->count())->toBe(0)
            ->and(fn () => new AnalyticsQuery('2026-10-01', '2026-10-01', conditions: [$condition]))->toThrow(InvalidArgumentException::class);
    }

    expect(SignalCondition::numericComparisonValueIsValid('properties.measurement', '1.25e-2'))->toBeTrue()
        ->and(SignalCondition::numericComparisonValueIsValid('revenue_minor', '100'))->toBeTrue()
        ->and(SignalCondition::numericComparisonValueIsValid('revenue_minor', '1.5'))->toBeFalse();
});
