<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Billing;

use AIArmada\CashierChip\Concerns\AllowsCoupons;
use AIArmada\CashierChip\Exceptions\InvalidCoupon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Traits\Conditionable;
use InvalidArgumentException;

/**
 * Fluent builder for creating CHIP checkout sessions.
 */
class CheckoutBuilder
{
    use AllowsCoupons;
    use Conditionable;

    protected ?Model $owner;

    protected bool $recurring = false;

    protected ?string $successUrl = null;

    protected ?string $cancelUrl = null;

    protected ?string $webhookUrl = null;

    /** @var array<string, mixed> */
    protected array $metadata = [];

    /** @var list<array{name: string, price: int, quantity: int, discount?: int}> */
    protected array $products = [];

    protected ?string $currency = null;

    /** @var array{email: string, full_name: string|null, phone: string|null}|null */
    protected ?array $customerDetails = null;

    /**
     * Create a new checkout builder instance.
     *
     * @param  Model|null  $owner
     * @return void
     */
    public function __construct($owner = null)
    {
        $this->owner = $owner;
    }

    /**
     * Request a recurring token for future payments.
     *
     * @return $this
     */
    public function recurring(bool $recurring = true)
    {
        $this->recurring = $recurring;

        return $this;
    }

    /**
     * Set the success URL.
     *
     * @return $this
     */
    public function successUrl(string $url)
    {
        $this->successUrl = $url;

        return $this;
    }

    /**
     * Set the cancel URL.
     *
     * @return $this
     */
    public function cancelUrl(string $url)
    {
        $this->cancelUrl = $url;

        return $this;
    }

    /**
     * Set the webhook URL.
     *
     * @return $this
     */
    public function webhookUrl(string $url)
    {
        $this->webhookUrl = $url;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return $this
     */
    public function withMetadata(array $metadata)
    {
        $this->metadata = array_merge($this->metadata, $metadata);

        return $this;
    }

    /**
     * Add a product to the checkout.
     *
     * @param  int  $price  Price in cents
     * @return $this
     */
    public function addProduct(string $name, int $price, int $quantity = 1)
    {
        $price = max(0, $price);
        $quantity = max(1, $quantity);

        $this->products[] = [
            'name' => $name,
            'price' => $price,
            'quantity' => $quantity,
        ];

        return $this;
    }

    /**
     * @param  array<array-key, mixed>  $products
     * @return $this
     */
    public function products(array $products)
    {
        $normalized = [];

        foreach ($products as $product) {
            if (! is_array($product)) {
                continue;
            }

            $name = $product['name'] ?? null;

            if (! is_string($name) || $name === '') {
                continue;
            }

            $normalized[] = [
                'name' => $name,
                'price' => max(0, (int) ($product['price'] ?? 0)),
                'quantity' => max(1, (int) ($product['quantity'] ?? 1)),
                'discount' => max(0, (int) ($product['discount'] ?? 0)),
            ];
        }

        $this->products = $normalized;

        return $this;
    }

    /**
     * Set the currency.
     *
     * @return $this
     */
    public function currency(string $currency)
    {
        $this->currency = $currency;

        return $this;
    }

    public function customer(string $email, ?string $fullName = null, ?string $phone = null): static
    {
        $email = mb_trim($email);

        if ($email === '') {
            throw new InvalidArgumentException('A guest customer email address is required.');
        }

        $this->customerDetails = [
            'email' => $email,
            'full_name' => $fullName === null ? null : mb_trim($fullName),
            'phone' => $phone === null ? null : mb_trim($phone),
        ];

        return $this;
    }

    /**
     * Create the checkout session.
     *
     * @param  int  $amount  Amount in cents
     * @param  array<string, mixed>  $options
     */
    public function create(int $amount, array $options = []): Checkout
    {
        $couponId = $this->couponId ?? $this->promotionCodeId;
        $products = $this->products;
        $metadata = $this->metadata;

        $configuredCurrency = $options['currency'] ?? $this->currency ?? config('cashier-chip.currency', 'MYR');
        $checkoutCurrency = mb_strtoupper(mb_trim(is_string($configuredCurrency) ? $configuredCurrency : ''));

        if ($checkoutCurrency === '' && is_string($this->currency)) {
            $checkoutCurrency = mb_strtoupper(mb_trim($this->currency));
        }

        if ($checkoutCurrency === '') {
            $checkoutCurrency = mb_strtoupper(mb_trim((string) config('cashier-chip.currency', 'MYR')));
        }

        if ($checkoutCurrency === '') {
            $checkoutCurrency = 'MYR';
        }

        if ($couponId) {
            $this->validateCouponForCheckout($couponId);

            $coupon = $this->retrieveCoupon($couponId);

            if ($coupon) {
                $couponCurrency = mb_strtoupper(mb_trim($coupon->currency()));

                if ($couponCurrency !== '' && $couponCurrency !== $checkoutCurrency) {
                    throw InvalidCoupon::currencyMismatch($couponId, $checkoutCurrency, $couponCurrency);
                }

                if (VoucherIntegration::service()->getRemainingUses($couponId) <= 0) {
                    throw InvalidCoupon::usageLimitReached($couponId);
                }

                $discount = $coupon->calculateDiscount($amount);
                $metadata['coupon_id'] = $couponId;
                $metadata['coupon_discount'] = $discount;

                if ($products === []) {
                    $amount = max(0, $amount - $discount);
                } else {
                    $products = $this->distributeDiscount($products, $discount);
                    $amount = array_sum(array_map(
                        fn (array $product): int => max(0, ((int) $product['price'] * max(1, (int) $product['quantity'])) - (int) ($product['discount'] ?? 0)),
                        $products,
                    ));
                }
            }
        }

        $options = array_merge([
            'recurring' => $this->recurring,
            'success_url' => $this->successUrl,
            'cancel_url' => $this->cancelUrl,
            'webhook_url' => $this->webhookUrl,
            'metadata' => $metadata,
            'products' => $products ?: null,
            'currency' => $this->currency,
            'customer' => $this->customerDetails,
            'allow_promotion_codes' => $this->allowPromotionCodes,
        ], $options);

        $options['currency'] = $checkoutCurrency;
        $options = array_filter($options, fn ($value) => ! is_null($value));

        return Checkout::create($this->owner, $amount, $options);
    }

    /**
     * @param  array<int, array{name: string, price: int, quantity: int, discount?: int}>  $products
     * @return array<int, array{name: string, price: int, quantity: int, discount?: int}>
     */
    private function distributeDiscount(array $products, int $discount): array
    {
        $remaining = max(0, $discount);

        foreach ($products as $index => $product) {
            if ($remaining === 0) {
                break;
            }

            $lineGross = max(0, (int) $product['price'] * max(1, (int) $product['quantity']));
            $currentDiscount = max(0, (int) ($product['discount'] ?? 0));
            $available = max(0, $lineGross - $currentDiscount);
            $applied = min($remaining, $available);

            if ($applied === 0) {
                continue;
            }

            $products[$index]['discount'] = $currentDiscount + $applied;
            $remaining -= $applied;
        }

        return $products;
    }

    /**
     * Create a checkout for a single charge.
     *
     * @param  int  $amount  Amount in cents
     * @param  array<string, mixed>  $options
     */
    public function charge(int $amount, string $description = 'Payment', array $options = []): Checkout
    {
        return $this->create($amount, array_merge([
            'reference' => $description,
        ], $options));
    }
}
