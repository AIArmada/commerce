<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Actions\BatchCreateOccurrencesAction;
use AIArmada\Events\Features\Catalog\Actions\SynchronizeEventContent;
use AIArmada\Events\Features\Catalog\Models\Event;
use Carbon\CarbonImmutable;

it('uses template ticket codes for omitted and blank values while retaining explicit overrides', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $event = Event::factory()->create();

        $created = BatchCreateOccurrencesAction::run(
            $event,
            [
                [
                    'title' => 'Day 1',
                    'starts_at' => CarbonImmutable::parse('2026-07-01 09:00:00'),
                    'ends_at' => CarbonImmutable::parse('2026-07-01 11:00:00'),
                    'timezone' => 'UTC',
                    'status' => 'scheduled',
                    'visibility' => 'public',
                    'delivery_mode' => 'in_person',
                ],
                [
                    'title' => 'Day 2',
                    'starts_at' => CarbonImmutable::parse('2026-07-02 09:00:00'),
                    'ends_at' => CarbonImmutable::parse('2026-07-02 11:00:00'),
                    'timezone' => 'UTC',
                    'status' => 'scheduled',
                    'visibility' => 'public',
                    'delivery_mode' => 'in_person',
                    'code' => 'day-two-explicit',
                ],
                [
                    'title' => 'Day 3',
                    'starts_at' => CarbonImmutable::parse('2026-07-03 09:00:00'),
                    'ends_at' => CarbonImmutable::parse('2026-07-03 11:00:00'),
                    'timezone' => 'UTC',
                    'status' => 'scheduled',
                    'visibility' => 'public',
                    'delivery_mode' => 'in_person',
                    'code' => '',
                ],
            ],
            [
                'code' => 'vip-default',
                'name' => 'VIP',
                'price' => 2500,
                'currency' => 'MYR',
                'quota' => 50,
            ],
        );

        expect($created)->toHaveCount(3);

        $codes = $created->map(fn ($occurrence): string => $occurrence->ticketTypes()->firstOrFail()->code)->all();

        expect($codes)->toBe(['vip-default', 'day-two-explicit', 'vip-default']);
    });
});

it('keeps the native action run entry point for event content synchronization', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $event = Event::factory()->create();

        SynchronizeEventContent::run($event, [
            'title' => '  Updated   title  ',
            'summary' => '<p>Updated summary</p>',
        ]);

        expect($event->fresh()->title)->toBe('Updated title')
            ->and($event->fresh()->summary)->toBe('Updated summary');
    });
});
