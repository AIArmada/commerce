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
                ->and($result->meta['reason'] ?? null)->not->toBe('owner_context_missing')
                ->and($result->meta['stuck_pending'])->toBe(1);

            expect($check->maxPendingHours(48))->toBe($check)
                ->and($check->maxProcessingHours(72))->toBe($check);

            $healthy = OwnerContext::withOwner(null, fn (): Result => $check->run());

            expect($healthy->meta['stuck_pending'])->toBe(0);

            expect($check->maxAge(12, 36))->toBe($check);

            $warning = OwnerContext::withOwner(null, fn (): Result => $check->run());

            expect($warning->status->equals(Status::warning()))->toBeTrue()
                ->and($warning->meta['max_pending_hours'])->toBe(12)
                ->and($warning->meta['max_processing_hours'])->toBe(36)
                ->and($warning->meta['stuck_pending'])->toBe(1);
        });
    });
});
