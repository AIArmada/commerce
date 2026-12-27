<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Support;

use AIArmada\Cashier\Contracts\SubscriptionContract;
use AIArmada\Cashier\Facades\Cashier;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class UnifiedSubscription
{
    public function __construct(
        public string $id,
        public string $gateway,
        public string $userId,
        public string $type,
        public string $planId,
        public int $amount,
        public string $currency,
        public int $quantity,
        public SubscriptionStatus $status,
        public ?CarbonImmutable $trialEndsAt,
        public ?CarbonImmutable $endsAt,
        public ?CarbonImmutable $nextBillingDate,
        public CarbonImmutable $createdAt,
        public Model $original,
        public string $billingInterval = 'month',
        public int $billingIntervalCount = 1,
    ) {}

    public static function fromStripe(Model $subscription): self
    {
        $attributes = $subscription->getAttributes();
        $trialEndsAt = $attributes['trial_ends_at'] ?? null;
        $endsAt = $attributes['ends_at'] ?? null;
        $createdAt = $attributes['created_at'] ?? CarbonImmutable::now();
        $billing = self::getStripeBilling($subscription);

        return new self(
            id: (string) $subscription->getKey(),
            gateway: 'stripe',
            userId: (string) ($attributes['user_id'] ?? ''),
            type: (string) ($attributes['type'] ?? 'default'),
            planId: (string) ($attributes['stripe_price'] ?? ($attributes['name'] ?? ($attributes['type'] ?? 'default'))),
            amount: $billing['amount'],
            currency: self::normalizeCurrency((string) ($attributes['currency'] ?? config('cashier.gateways.stripe.currency', config('cashier.currency', 'MYR')))),
            quantity: (int) ($attributes['quantity'] ?? 1),
            status: self::normalizeStripeStatus($subscription),
            trialEndsAt: $trialEndsAt ? CarbonImmutable::parse($trialEndsAt) : null,
            endsAt: $endsAt ? CarbonImmutable::parse($endsAt) : null,
            nextBillingDate: self::calculateStripeNextBilling($subscription),
            createdAt: CarbonImmutable::parse($createdAt),
            original: $subscription,
            billingInterval: $billing['interval'],
            billingIntervalCount: $billing['interval_count'],
        );
    }

    public static function fromChip(Model $subscription): self
    {
        $attributes = $subscription->getAttributes();
        $trialEndsAt = $attributes['trial_ends_at'] ?? null;
        $endsAt = $attributes['ends_at'] ?? null;
        $nextBillingAt = $attributes['next_billing_at'] ?? null;
        $createdAt = $attributes['created_at'] ?? CarbonImmutable::now();

        return new self(
            id: (string) $subscription->getKey(),
            gateway: 'chip',
            userId: (string) ($attributes['billable_id'] ?? $attributes['user_id'] ?? ''),
            type: (string) ($attributes['type'] ?? 'default'),
            planId: (string) ($attributes['plan_id'] ?? ($attributes['chip_price'] ?? ($attributes['name'] ?? ($attributes['type'] ?? 'default')))),
            amount: self::getChipAmount($subscription),
            currency: self::normalizeCurrency((string) ($attributes['currency'] ?? config('cashier.gateways.chip.currency', config('cashier-chip.currency', config('cashier.currency', 'MYR'))))),
            quantity: (int) ($attributes['quantity'] ?? 1),
            status: self::normalizeChipStatus($subscription),
            trialEndsAt: $trialEndsAt ? CarbonImmutable::parse($trialEndsAt) : null,
            endsAt: $endsAt ? CarbonImmutable::parse($endsAt) : null,
            nextBillingDate: $nextBillingAt ? CarbonImmutable::parse($nextBillingAt) : null,
            createdAt: CarbonImmutable::parse($createdAt),
            original: $subscription,
            billingInterval: is_string($attributes['billing_interval'] ?? null) && $attributes['billing_interval'] !== '' ? $attributes['billing_interval'] : 'month',
            billingIntervalCount: max(1, (int) ($attributes['billing_interval_count'] ?? 1)),
        );
    }

    public static function fromGateway(SubscriptionContract $subscription): self
    {
        $original = $subscription->asGatewaySubscription();

        if (! $original instanceof Model) {
            throw new InvalidArgumentException('A gateway subscription must expose its Eloquent model.');
        }

        return match ($subscription->gateway()) {
            'stripe' => self::fromStripe($original),
            'chip' => self::fromChip($original),
            default => throw new InvalidArgumentException("Unsupported subscription gateway [{$subscription->gateway()}]."),
        };
    }

    public function contract(): SubscriptionContract
    {
        return Cashier::gateway($this->gateway)->toSubscriptionContract($this->original);
    }

    public static function isActiveModel(string $gateway, Model $subscription): bool
    {
        return self::statusForModel($gateway, $subscription)->isActive();
    }

    public static function statusForModel(string $gateway, Model $subscription): SubscriptionStatus
    {
        return match ($gateway) {
            'stripe' => self::normalizeStripeStatus($subscription),
            'chip' => self::normalizeChipStatus($subscription),
            default => throw new InvalidArgumentException("Unsupported subscription gateway [{$gateway}]."),
        };
    }

    public function formattedAmount(): string
    {
        return MoneyFormatter::formatMinor($this->amount, $this->currency);
    }

    public function billingCycle(): string
    {
        $planLower = mb_strtolower($this->planId);

        if (str_contains($planLower, 'annual') || str_contains($planLower, 'yearly')) {
            return self::translatedCycle('yearly', 'Yearly');
        }

        if (str_contains($planLower, 'quarter')) {
            return self::translatedCycle('quarterly', 'Quarterly');
        }

        return self::translatedCycle('monthly', 'Monthly');
    }

    private static function translatedCycle(string $key, string $fallback): string
    {
        $translation = __('cashier::subscriptions.cycle.' . $key);

        return $translation === 'cashier::subscriptions.cycle.' . $key ? $fallback : $translation;
    }

    public function needsAttention(): bool
    {
        return in_array($this->status, [
            SubscriptionStatus::PastDue,
            SubscriptionStatus::Incomplete,
        ]);
    }

    /**
     * @return array{label: string, icon: string, color: string, dashboard_url: string}
     */
    public function gatewayConfig(): array
    {
        return app(GatewayDetector::class)->getGatewayConfig($this->gateway);
    }

    public function externalDashboardUrl(): string
    {
        $baseUrl = $this->gatewayConfig()['dashboard_url'];

        return match ($this->gateway) {
            'stripe' => "{$baseUrl}/subscriptions/{$this->getExternalId()}",
            'chip' => "{$baseUrl}/subscriptions/{$this->getExternalId()}",
            default => $baseUrl,
        };
    }

    public function getExternalId(): string
    {
        $attributes = $this->original->getAttributes();

        return match ($this->gateway) {
            'stripe' => (string) ($attributes['stripe_id'] ?? $this->id),
            'chip' => (string) ($attributes['chip_id'] ?? ($attributes['chip_subscription_id'] ?? $this->id)),
            default => $this->id,
        };
    }

    private static function normalizeCurrency(string $currency): string
    {
        $currency = mb_strtoupper(mb_trim($currency));

        return $currency !== '' ? $currency : 'MYR';
    }

    /**
     * @return array{amount: int, interval: string, interval_count: int}
     */
    private static function getStripeBilling(Model $subscription): array
    {
        $items = self::stripeItems($subscription);
        $amount = 0;
        $interval = 'month';
        $intervalCount = 1;
        $scheduleResolved = false;

        foreach ($items as $item) {
            if (! is_object($item)) {
                continue;
            }

            $priceId = self::stripeItemValue($item, 'stripe_price');
            $priceId = is_string($priceId) && mb_trim($priceId) !== '' ? mb_trim($priceId) : null;
            $quantity = self::stripeItemValue($item, 'quantity');
            $quantity = is_numeric($quantity) ? max(0, (int) $quantity) : 0;
            $explicitUnitAmount = self::stripeItemValue($item, 'unit_amount');

            if (is_numeric($explicitUnitAmount)) {
                $amount += max(0, (int) $explicitUnitAmount) * $quantity;

                continue;
            }

            $price = StripePriceCatalog::resolve($priceId);

            if ($price !== null) {
                $amount += $price['unit_amount'] * $quantity;

                if (! $scheduleResolved) {
                    $interval = $price['interval'];
                    $intervalCount = $price['interval_count'];
                    $scheduleResolved = true;
                }
            }
        }

        if (! $scheduleResolved) {
            $subscriptionPrice = $subscription->getAttributes()['stripe_price'] ?? null;
            $price = is_string($subscriptionPrice) ? StripePriceCatalog::resolve($subscriptionPrice) : null;

            if ($price !== null) {
                $interval = $price['interval'];
                $intervalCount = $price['interval_count'];
            }
        }

        return [
            'amount' => $amount,
            'interval' => $interval,
            'interval_count' => $intervalCount,
        ];
    }

    /**
     * @return iterable<int, mixed>
     */
    private static function stripeItems(Model $subscription): iterable
    {
        if ($subscription->relationLoaded('items')) {
            $items = $subscription->getRelation('items');

            return is_iterable($items) ? $items : [];
        }

        if (! method_exists($subscription, 'items')) {
            return [];
        }

        $items = $subscription->items();

        if ($items instanceof Relation) {
            return $items->get();
        }

        return [];
    }

    private static function stripeItemValue(object $item, string $attribute): mixed
    {
        if (method_exists($item, 'getAttribute')) {
            return $item->getAttribute($attribute);
        }

        return $item->{$attribute} ?? null;
    }

    private static function getChipAmount(Model $subscription): int
    {
        $attributes = $subscription->getAttributes();

        if (isset($attributes['amount'])) {
            return (int) $attributes['amount'];
        }

        if ($subscription->relationLoaded('items')) {
            $items = $subscription->getRelation('items');

            if (is_iterable($items)) {
                $total = 0;

                foreach ($items as $item) {
                    if (! is_object($item)) {
                        continue;
                    }

                    $total += (int) (($item->quantity ?? 0) * ($item->unit_amount ?? 0));
                }

                return $total;
            }

            return 0;
        }

        if (! method_exists($subscription, 'items')) {
            return 0;
        }

        $items = $subscription->items();

        if ($items instanceof Relation) {
            return (int) $items->sum(DB::raw('quantity * unit_amount'));
        }

        if (is_object($items) && method_exists($items, 'sum')) {
            return (int) $items->sum(DB::raw('quantity * unit_amount'));
        }

        if (is_object($items) && method_exists($items, 'exists') && ! $items->exists()) {
            return 0;
        }

        return 0;
    }

    private static function normalizeStripeStatus(Model $subscription): SubscriptionStatus
    {
        if (method_exists($subscription, 'onGracePeriod') && $subscription->onGracePeriod()) {
            return SubscriptionStatus::OnGracePeriod;
        }

        if (method_exists($subscription, 'canceled') && $subscription->canceled()) {
            return SubscriptionStatus::Canceled;
        }

        if (method_exists($subscription, 'onTrial') && $subscription->onTrial()) {
            return SubscriptionStatus::OnTrial;
        }

        $stripeStatus = $subscription->getAttributes()['stripe_status'] ?? null;
        $stripeStatus = is_string($stripeStatus) ? mb_strtolower(mb_trim($stripeStatus)) : null;

        return match ($stripeStatus) {
            'active' => SubscriptionStatus::Active,
            'trialing' => SubscriptionStatus::OnTrial,
            'past_due' => SubscriptionStatus::PastDue,
            'canceled' => SubscriptionStatus::Canceled,
            'incomplete' => SubscriptionStatus::Incomplete,
            'incomplete_expired' => SubscriptionStatus::Expired,
            'unpaid' => SubscriptionStatus::Unpaid,
            'paused' => SubscriptionStatus::Paused,
            default => SubscriptionStatus::Unknown,
        };
    }

    private static function normalizeChipStatus(Model $subscription): SubscriptionStatus
    {
        if (method_exists($subscription, 'onGracePeriod') && $subscription->onGracePeriod()) {
            return SubscriptionStatus::OnGracePeriod;
        }

        if (method_exists($subscription, 'canceled') && $subscription->canceled()) {
            return SubscriptionStatus::Canceled;
        }

        if (method_exists($subscription, 'onTrial') && $subscription->onTrial()) {
            return SubscriptionStatus::OnTrial;
        }

        $attributes = $subscription->getAttributes();
        $status = $attributes['chip_status'] ?? $attributes['status'] ?? null;
        $status = $status instanceof BackedEnum ? (string) $status->value : $status;
        $status = is_string($status) ? mb_strtolower(mb_trim($status)) : null;

        return match ($status) {
            'active' => SubscriptionStatus::Active,
            'trialing', 'trial' => SubscriptionStatus::OnTrial,
            'past_due' => SubscriptionStatus::PastDue,
            'canceled', 'cancelled' => SubscriptionStatus::Canceled,
            'paused' => SubscriptionStatus::Paused,
            'incomplete' => SubscriptionStatus::Incomplete,
            'incomplete_expired', 'expired' => SubscriptionStatus::Expired,
            'unpaid' => SubscriptionStatus::Unpaid,
            default => SubscriptionStatus::Unknown,
        };
    }

    private static function calculateStripeNextBilling(Model $subscription): ?CarbonImmutable
    {
        $attributes = $subscription->getAttributes();

        if (($attributes['ends_at'] ?? null) !== null) {
            return null;
        }

        $trialEndsAt = $attributes['trial_ends_at'] ?? null;

        if ($trialEndsAt !== null && CarbonImmutable::parse($trialEndsAt)->isFuture()) {
            return CarbonImmutable::parse($trialEndsAt);
        }

        $currentPeriodEnd = $attributes['current_period_end'] ?? null;

        if ($currentPeriodEnd !== null) {
            return is_numeric($currentPeriodEnd)
                ? CarbonImmutable::createFromTimestamp((int) $currentPeriodEnd)
                : CarbonImmutable::parse((string) $currentPeriodEnd);
        }

        return null;
    }
}
