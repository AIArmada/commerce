<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Billing;

use AIArmada\CashierChip\Payment\Payment;
use AIArmada\CashierChip\Support\RedirectUrlValidator;
use AIArmada\Chip\Data\PurchaseData;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Jsonable;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use JsonSerializable;
use ReturnTypeWillChange;
use Symfony\Component\HttpFoundation\Response;

/**
 * CHIP Checkout wrapper class.
 *
 * Creates CHIP purchases that redirect the customer to CHIP's checkout page.
 */
class Checkout implements Arrayable, Jsonable, JsonSerializable, Responsable
{
    protected ?Model $owner;

    protected PurchaseData $purchase;

    public function __construct(?Model $owner, PurchaseData $purchase)
    {
        $this->owner = $owner;
        $this->purchase = $purchase;
    }

    /**
     * Dynamically get values from the purchase.
     *
     * @return mixed
     */
    public function __get(string $key)
    {
        return $this->purchase->{$key} ?? null;
    }

    public static function guest(): CheckoutBuilder
    {
        return new CheckoutBuilder;
    }

    /**
     * Begin a new customer checkout session.
     *
     * @param  Model  $owner
     */
    public static function customer($owner): CheckoutBuilder
    {
        return new CheckoutBuilder($owner);
    }

    /**
     * Create a new checkout session.
     *
     * @param  Model|null  $owner
     * @param  int  $amount  Amount in cents
     * @param  array<string, mixed>  $options
     */
    public static function create($owner, int $amount, array $options = []): self
    {
        Cashier::assertAmountWithinBounds($amount);

        $currency = $options['currency'] ?? config('cashier-chip.currency', 'MYR');
        $currency = is_string($currency) ? mb_strtoupper(mb_trim($currency)) : '';

        if ($currency === '') {
            $currency = mb_strtoupper(mb_trim((string) config('cashier-chip.currency', 'MYR')));
        }

        if ($currency === '') {
            $currency = 'MYR';
        }

        RedirectUrlValidator::assertValid($options['success_url'] ?? null, 'success_url');
        RedirectUrlValidator::assertValid($options['failure_url'] ?? null, 'failure_url');
        RedirectUrlValidator::assertValid($options['cancel_url'] ?? null, 'cancel_url');
        RedirectUrlValidator::assertValid($options['webhook_url'] ?? null, 'webhook_url');

        $metadata = isset($options['metadata']) && is_array($options['metadata'])
            ? $options['metadata']
            : [];

        if ($owner instanceof Model) {
            $metadata = array_merge($metadata, [
                'billable_type' => $owner->getMorphClass(),
                'billable_id' => (string) $owner->getKey(),
            ]);
        }

        $builder = Cashier::chip()->purchase()
            ->currency($currency);

        if (isset($options['products'])) {
            foreach ($options['products'] as $product) {
                $quantity = max(1, (int) ($product['quantity'] ?? 1));
                $price = max(0, (int) ($product['price'] ?? 0));
                $discount = max(0, (int) ($product['discount'] ?? 0));

                $builder->addProductCents(
                    name: (string) ($product['name'] ?? ''),
                    priceInCents: $price,
                    quantity: $quantity,
                    discountInCents: $discount
                );
            }
        } else {
            $builder->addProductCents(
                name: $options['reference'] ?? 'Payment',
                priceInCents: $amount
            );
        }

        $guestCustomer = is_array($options['customer'] ?? null) ? $options['customer'] : null;

        if ($owner) {
            if (method_exists($owner, 'chipId') && $owner->chipId()) {
                $builder->clientId($owner->chipId());
            } else {
                $email = method_exists($owner, 'chipEmail') ? $owner->chipEmail() : ($owner->email ?? null);
                $fullName = method_exists($owner, 'chipName') ? $owner->chipName() : ($owner->name ?? null);
                $phone = method_exists($owner, 'chipPhone') ? $owner->chipPhone() : ($owner->phone ?? null);

                $builder->customer(
                    email: is_string($email) ? $email : '',
                    fullName: is_string($fullName) ? $fullName : null,
                    phone: is_string($phone) ? $phone : null,
                );
            }
        } elseif ($guestCustomer !== null) {
            $email = $guestCustomer['email'] ?? null;
            $fullName = $guestCustomer['full_name'] ?? null;
            $phone = $guestCustomer['phone'] ?? null;

            if (is_string($email) && mb_trim($email) !== '') {
                $builder->customer(
                    email: mb_trim($email),
                    fullName: is_string($fullName) && mb_trim($fullName) !== '' ? mb_trim($fullName) : null,
                    phone: is_string($phone) && mb_trim($phone) !== '' ? mb_trim($phone) : null,
                );
            }
        }

        if (isset($options['success_url'])) {
            $builder->successUrl($options['success_url']);
        }

        if (isset($options['cancel_url'])) {
            $builder->cancelUrl($options['cancel_url']);
        }

        if (isset($options['failure_url'])) {
            $builder->failureUrl($options['failure_url']);
        }

        if (isset($options['webhook_url'])) {
            $builder->webhook($options['webhook_url']);
        }

        if (isset($options['send_receipt'])) {
            $builder->sendReceipt($options['send_receipt']);
        }

        if ($options['recurring'] ?? false) {
            $builder->forceRecurring(true);
        }

        if (isset($options['reference'])) {
            $builder->reference($options['reference']);
        }

        if ($metadata !== []) {
            $builder->metadata($metadata);
        }

        $purchase = $builder->create();

        return new self($owner, $purchase);
    }

    public function url(): ?string
    {
        return $this->purchase->getCheckoutUrl();
    }

    public function id(): string
    {
        return $this->purchase->id;
    }

    public function redirect(): RedirectResponse
    {
        return Redirect::to($this->url() ?? '', 303);
    }

    /**
     * Create an HTTP response that represents the object.
     *
     * @param  Request  $request
     * @return Response
     */
    public function toResponse($request)
    {
        return $this->redirect();
    }

    /**
     * Get the owner of the checkout session.
     *
     * @return Model|null
     */
    public function owner()
    {
        return $this->owner;
    }

    public function asChipPurchase(): PurchaseData
    {
        return $this->purchase;
    }

    public function asPayment(): Payment
    {
        return new Payment($this->purchase);
    }

    /**
     * Get the instance as an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->purchase->toArray();
    }

    public function toJson($options = 0): string
    {
        return json_encode($this->jsonSerialize(), $options | JSON_THROW_ON_ERROR);
    }

    /**
     * Convert the object into something JSON serializable.
     *
     * @return array<string, mixed>
     */
    #[ReturnTypeWillChange]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
