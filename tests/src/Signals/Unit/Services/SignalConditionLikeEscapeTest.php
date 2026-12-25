<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Support\SignalCondition;
use Carbon\CarbonImmutable;

uses(SignalsTestCase::class);

function seedLikeEscapeEvents(): array
{
    $property = TrackedProperty::query()->create([
        'name' => 'Like Escape Property',
        'slug' => 'like-escape-property',
        'write_key' => 'like-escape-key',
    ]);

    $percent = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 10:05:00'),
        'event_name' => 'page.view',
        'path' => '/sale-100%-off',
        'source' => 'promo_a',
    ]);

    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 10:06:00'),
        'event_name' => 'page.view',
        'path' => '/sale-1000-off',
        'source' => 'promoXa',
    ]);

    return [$property, $percent];
}

it('matches escaped percent signs in direct-field contains searches', function (): void {
    [$property, $percent] = seedLikeEscapeEvents();

    $matches = SignalCondition::applyToQuery(
        SignalEvent::query()->where('tracked_property_id', $property->id),
        [['field' => 'path', 'operator' => 'contains', 'value' => '100%']],
    )->get();

    expect($matches->pluck('id')->all())->toBe([$percent->id]);
});

it('matches escaped underscores literally in direct-field searches', function (): void {
    [$property] = seedLikeEscapeEvents();

    $matches = SignalCondition::applyToQuery(
        SignalEvent::query()->where('tracked_property_id', $property->id),
        [['field' => 'source', 'operator' => 'contains', 'value' => 'promo_a']],
    )->get();

    expect($matches)->toHaveCount(1)
        ->and($matches->first()?->source)->toBe('promo_a');
});

it('matches escaped wildcards with prefix and suffix operators', function (): void {
    [$property, $percent] = seedLikeEscapeEvents();

    $prefixed = SignalCondition::applyToQuery(
        SignalEvent::query()->where('tracked_property_id', $property->id),
        [['field' => 'path', 'operator' => 'starts_with', 'value' => '/sale-100%']],
    )->get();

    $suffixed = SignalCondition::applyToQuery(
        SignalEvent::query()->where('tracked_property_id', $property->id),
        [['field' => 'path', 'operator' => 'ends_with', 'value' => '100%-off']],
    )->get();

    expect($prefixed->pluck('id')->all())->toBe([$percent->id])
        ->and($suffixed->pluck('id')->all())->toBe([$percent->id]);
});

it('binds JSON property paths for escaped matching and membership', function (): void {
    [$property, $percent] = seedLikeEscapeEvents();
    $percent->update(['properties' => ['campaign-code' => 'promo_a']]);

    $query = SignalEvent::query()->where('tracked_property_id', $property->id);

    $contains = SignalCondition::applyToQuery(clone $query, [
        ['field' => 'properties.campaign-code', 'operator' => 'contains', 'value' => 'promo_'],
    ]);
    $membership = SignalCondition::applyToQuery(clone $query, [
        ['field' => 'properties.campaign-code', 'operator' => 'in', 'value' => 'promo_a,promo_b'],
    ]);

    expect($contains->getBindings())->toContain('%promo\\_%')
        ->and($contains->pluck('id')->all())->toBe([$percent->id])
        ->and($membership->pluck('id')->all())->toBe([$percent->id]);
});

it('compares native JSONB numbers without casting mixed property values', function (): void {
    [$property, $matching] = seedLikeEscapeEvents();
    $matching->update([
        'properties' => ['checkout' => ['attempts' => 12.5]],
        'property_types' => ['checkout' => ['attempts' => 'number']],
    ]);

    foreach ([
        ['not numeric', 'string'],
        ['not numeric', 'number'],
        ['100', 'string'],
        [false, 'boolean'],
        [null, 'null'],
        [2, 'number'],
    ] as [$value, $type]) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id,
            'occurred_at' => CarbonImmutable::parse('2026-03-10 10:07:00'),
            'event_name' => 'page.view',
            'properties' => ['checkout' => ['attempts' => $value]],
            'property_types' => ['checkout' => ['attempts' => $type]],
        ]);
    }

    $matches = SignalCondition::applyToQuery(
        SignalEvent::query()->where('tracked_property_id', $property->id),
        [['field' => 'properties.checkout.attempts', 'operator' => 'greater_than', 'value' => '10']],
    );

    expect($matches->pluck('id')->all())->toBe([$matching->id]);
});

it('uses exact integer predicates for direct telemetry fields and fails closed for invalid values', function (): void {
    [$property, $matching] = seedLikeEscapeEvents();
    $matching->update(['active_duration_milliseconds' => 12000]);

    $conditions = [['field' => 'active_duration_milliseconds', 'operator' => 'greater_than', 'value' => '10000']];
    $query = SignalEvent::query()->where('tracked_property_id', $property->id);

    expect(SignalCondition::applyToQuery(clone $query, $conditions)->pluck('id')->all())->toBe([$matching->id])
        ->and(SignalCondition::matches($matching->fresh()->toArray(), $conditions))->toBeTrue();

    foreach ([['greater_than', 'invalid'], ['contains', '12'], ['in', '12,no'], ['equals', '999999999999999999999']] as [$operator, $value]) {
        $conditions = [['field' => 'active_duration_milliseconds', 'operator' => $operator, 'value' => $value]];

        expect(SignalCondition::applyToQuery(clone $query, $conditions)->count())->toBe(0)
            ->and(SignalCondition::matches($matching->fresh()->toArray(), $conditions))->toBeFalse();
    }
});

it('keeps direct and JSON text matching consistent between PostgreSQL and in-memory conditions', function (): void {
    [$property, $matching] = seedLikeEscapeEvents();
    $matching->update(['properties' => ['campaign-code' => 'PROMO_a']]);
    $query = SignalEvent::query()->where('tracked_property_id', $property->id);

    foreach ([['path', 'starts_with', '/SALE-100%'], ['path', 'ends_with', '100%-OFF'], ['source', 'contains', 'PROMO_A'], ['properties.campaign-code', 'contains', 'promo_a']] as [$field, $operator, $value]) {
        $conditions = [['field' => $field, 'operator' => $operator, 'value' => $value]];

        expect(SignalCondition::applyToQuery(clone $query, $conditions)->pluck('id')->all())->toBe([$matching->id])
            ->and(SignalCondition::matches($matching->fresh()->toArray(), $conditions))->toBeTrue();
    }

    expect(SignalCondition::isSupportedField('properties.checkout..attempts'))->toBeFalse()
        ->and(SignalCondition::isSupportedField('properties.checkout.'))->toBeFalse()
        ->and(SignalCondition::matches(['properties' => ['attempts' => '12'], 'property_types' => ['attempts' => 'number']], [['field' => 'properties.attempts', 'operator' => 'greater_than', 'value' => '10']]))->toBeFalse();
});
