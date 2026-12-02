<?php

declare(strict_types=1);

use AIArmada\CashierChip\Exceptions\IncompletePayment;
use AIArmada\CashierChip\Support\ChargeRateLimit;
use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\RateLimiter;

uses(CashierChipTestCase::class);

it('separates billable identity namespaces while sharing a provider client limit', function (): void {
    $one = new class extends Model
    {
        public function getMorphClass(): string
        {
            return 'first-billable';
        }
    };
    $two = new class extends Model
    {
        public function getMorphClass(): string
        {
            return 'second-billable';
        }
    };
    $one->setAttribute('id', 42);
    $two->setAttribute('id', 42);

    config()->set('cashier-chip.rate_limits.charges_per_minute', 1);
    $method = new ReflectionMethod(ChargeRateLimit::class, 'key');

    foreach ([[$one, null], [$two, null], [$one, '42']] as [$model, $client]) {
        RateLimiter::clear($method->invoke(null, $model, $client));
    }

    ChargeRateLimit::consume($one, null);
    ChargeRateLimit::consume($two, null);
    ChargeRateLimit::consume($one, '42');

    expect(fn () => ChargeRateLimit::consume($one, null))->toThrow(IncompletePayment::class)
        ->and(fn () => ChargeRateLimit::consume($two, '42'))->toThrow(IncompletePayment::class);
});
