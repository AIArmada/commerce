<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Health\OrderProcessingCheck;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\PendingPayment;
use Spatie\Health\Checks\Result;
use Spatie\Health\Enums\Status;

describe('OrderProcessingCheck Health Check', function (): void {
    describe('Health Check Execution', function (): void {
        it('checks actual thresholds in explicit global owner context', function (): void {
            config()->set('orders.owner.enabled', true);
            config()->set('orders.owner.include_global', false);
            config()->set('orders.owner.auto_assign_on_create', false);

            $order = OwnerContext::withOwner(null, fn (): Order => Order::query()->create([
                'owner_type' => null,
                'owner_id' => null,
                'status' => PendingPayment::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]));

            $order->forceFill([
                'created_at' => now()->subHours(30),
            ])->saveQuietly();

            $check = new OrderProcessingCheck;

            $result = OwnerContext::withOwner(null, fn (): Result => $check->run());

            expect($result->status->equals(Status::warning()))->toBeTrue()
                ->and($result->meta)->toBe([
                    'stuck_pending' => 1,
                    'stuck_processing' => 0,
                    'max_pending_hours' => 24,
                    'max_processing_hours' => 48,
                ])
                ->and($result->notificationMessage)->toBe('1 orders pending payment for >24h');

            expect($check->maxPendingHours(48))->toBe($check)
                ->and($check->maxProcessingHours(72))->toBe($check);

            $healthy = OwnerContext::withOwner(null, fn (): Result => $check->run());

            expect($healthy->status->equals(Status::ok()))->toBeTrue()
                ->and($healthy->notificationMessage)->toBe('Order processing is healthy')
                ->and($healthy->meta)->toBe([
                    'orders_today' => 0,
                    'stuck_pending' => 0,
                    'stuck_processing' => 0,
                ]);

            expect($check->maxAge(12, 36))->toBe($check);

            $warning = OwnerContext::withOwner(null, fn (): Result => $check->run());

            expect($warning->status->equals(Status::warning()))->toBeTrue()
                ->and($warning->notificationMessage)->toBe('1 orders pending payment for >12h')
                ->and($warning->meta)->toBe([
                    'stuck_pending' => 1,
                    'stuck_processing' => 0,
                    'max_pending_hours' => 12,
                    'max_processing_hours' => 36,
                ]);
        });
    });
});
