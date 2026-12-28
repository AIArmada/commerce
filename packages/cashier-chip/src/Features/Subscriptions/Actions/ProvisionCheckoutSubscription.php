<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Features\Subscriptions\Actions;

use AIArmada\CashierChip\Billing\BillableModel;
use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Billing\CustomerOwnerResolver;
use AIArmada\CashierChip\Data\BillingCycle;
use AIArmada\CashierChip\Enums\SubscriptionStatus;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final class ProvisionCheckoutSubscription
{
    /**
     * @param  array<array-key, array<string, mixed>>  $items
     */
    public function handle(
        Model $billable,
        string $type,
        array $items,
        BillingCycle $cycle,
        ?CarbonInterface $trialEndsAt = null,
        ?string $couponId = null,
        int $couponDiscount = 0,
        ?string $couponDuration = null,
        ?string $chipId = null,
    ): Subscription {
        if (! $billable instanceof BillableModel || EloquentRecordReference::fromModel($billable) === null) {
            throw new InvalidArgumentException('A persisted CHIP billable is required to provision checkout subscriptions.');
        }

        if ($items === [] || mb_trim($type) === '') {
            throw new InvalidArgumentException('A checkout subscription requires a type and at least one item.');
        }

        foreach ($items as $item) {
            if (! is_string($item['price'] ?? null) || mb_trim($item['price']) === '') {
                throw new InvalidArgumentException('Each subscription item requires a non-empty price identifier.');
            }

            if (isset($item['quantity']) && (! is_int($item['quantity']) || $item['quantity'] < 1)) {
                throw new InvalidArgumentException('Subscription item quantity must be a positive integer.');
            }

            if (isset($item['unit_amount']) && (! is_int($item['unit_amount']) || $item['unit_amount'] < 0)) {
                throw new InvalidArgumentException('Subscription item unit amount must be a non-negative integer.');
            }
        }

        $ownerAttributes = $this->ownerAttributes($billable);
        $subscriptionClass = Cashier::$subscriptionModel;

        if (! is_a($subscriptionClass, Subscription::class, true)) {
            throw new LogicException('Configured subscription model must extend the CHIP subscription model.');
        }

        if (is_string($chipId) && $chipId !== '') {
            $existing = Subscription::query()->forOwner(includeGlobal: false)->where('chip_id', $chipId)->first();

            if ($existing instanceof Subscription) {
                return $existing;
            }
        }

        $rawFirstItem = reset($items);
        $singlePrice = count($items) === 1;
        $firstPrice = null;
        $firstQuantity = null;

        if ($singlePrice) {
            $candidatePrice = data_get($rawFirstItem, 'price');
            $firstPrice = is_string($candidatePrice) ? $candidatePrice : null;
            $candidateQuantity = data_get($rawFirstItem, 'quantity', 1);
            $firstQuantity = is_int($candidateQuantity) && $candidateQuantity >= 1 ? $candidateQuantity : 1;
        }

        $trial = $trialEndsAt === null ? null : CarbonImmutable::instance($trialEndsAt);
        $nextBillingAt = $trial !== null && $trial->isFuture()
            ? $trial
            : CarbonImmutable::now();

        try {
            /** @var Subscription $subscription */
            $subscription = DB::transaction(function () use ($billable, $ownerAttributes, $subscriptionClass, $type, $items, $firstPrice, $firstQuantity, $singlePrice, $trial, $nextBillingAt, $cycle, $couponId, $couponDiscount, $couponDuration, $chipId): Subscription {
                $subscription = new $subscriptionClass;
                $subscription->forceFill([
                    ...$ownerAttributes,
                    'billable_type' => $billable->getMorphClass(),
                    'billable_id' => (string) $billable->getKey(),
                    'type' => $type,
                    'chip_id' => is_string($chipId) && $chipId !== '' ? $chipId : (string) Str::uuid(),
                    'chip_status' => SubscriptionStatus::Incomplete,
                    'chip_price' => $singlePrice ? $firstPrice : null,
                    'quantity' => $singlePrice ? $firstQuantity : null,
                    'billing_interval' => $cycle->interval,
                    'billing_interval_count' => $cycle->count,
                    'trial_ends_at' => $trial,
                    'trial_started_at' => $trial !== null ? CarbonImmutable::now() : null,
                    'next_billing_at' => $nextBillingAt,
                    'coupon_id' => $couponId,
                    'coupon_discount' => $couponDiscount > 0 ? $couponDiscount : null,
                    'coupon_duration' => $couponId !== null ? ($couponDuration ?? 'once') : null,
                    'coupon_applied_at' => $couponId !== null ? CarbonImmutable::now() : null,
                ]);
                $subscription->save();

                foreach ($items as $item) {
                    $subscriptionItem = $subscription->items()->make();
                    $subscriptionItem->forceFill([
                        ...$ownerAttributes,
                        'chip_id' => (string) Str::uuid(),
                        'chip_product' => is_string($item['product'] ?? null) ? $item['product'] : null,
                        'chip_price' => (string) $item['price'],
                        'quantity' => $item['quantity'] ?? 1,
                        'unit_amount' => $item['unit_amount'] ?? null,
                    ]);
                    $subscriptionItem->save();
                }

                return $subscription->refresh();
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (is_string($chipId) && $chipId !== '') {
                $existing = Subscription::query()->forOwner(includeGlobal: false)->where('chip_id', $chipId)->first();

                if ($existing instanceof Subscription) {
                    return $existing;
                }
            }

            throw $exception;
        }

        return $subscription;
    }

    /** @return array{owner_type?: string, owner_id?: string} */
    private function ownerAttributes(Model $billable): array
    {
        $config = OwnerScopeConfigFactory::fromConfig('cashier-chip.owner');

        if (! $config->enabled) {
            return [];
        }

        $owner = OwnerContext::resolve();

        if ($owner === null) {
            throw new AuthorizationException('Owner context is required to provision checkout subscriptions when owner scoping is enabled.');
        }

        if ((bool) config('cashier-chip.owner.validate_billable_owner', true)
            && ! app(CustomerOwnerResolver::class)->canAccess($billable, $owner)) {
            throw new AuthorizationException('Cross-tenant subscription write blocked.');
        }

        return [
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => (string) $owner->getKey(),
        ];
    }
}
