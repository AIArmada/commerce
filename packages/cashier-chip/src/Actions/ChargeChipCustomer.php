<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Actions;

use AIArmada\CashierChip\Billing\BillableModel;
use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Exceptions\IncompletePayment;
use AIArmada\CashierChip\Payment\Payment;
use AIArmada\CashierChip\Support\IdempotencyKey;
use AIArmada\CashierChip\Support\RedirectUrlValidator;
use AIArmada\Chip\Data\PurchaseData;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\RateLimiter;
use Lorisleiva\Actions\Concerns\AsAction;
use SensitiveParameter;

final class ChargeChipCustomer
{
    use AsAction;

    /**
     * @param  Model&BillableModel  $billable
     * @param  array<string, mixed>  $options
     * @param  (Closure(PurchaseData): void)|null  $onPurchaseCreated
     *
     * @throws IncompletePayment
     */
    public function handle(
        Model $billable,
        int $amount,
        #[SensitiveParameter]
        ?string $recurringToken = null,
        array $options = [],
        ?Closure $onPurchaseCreated = null,
    ): Payment {
        Cashier::assertAmountWithinBounds($amount);

        $rateLimitKey = 'cashier-chip:charge:' . ($billable->chipId() ?? $billable->getKey());
        $executed = RateLimiter::attempt(
            key: $rateLimitKey,
            maxAttempts: (int) config('cashier-chip.rate_limits.charges_per_minute', 30),
            callback: fn (): bool => true,
            decaySeconds: 60
        );

        if (! $executed) {
            throw new IncompletePayment(
                new Payment(PurchaseData::from([
                    'id' => 'rate_limited',
                    'status' => 'error',
                    'purchase' => ['currency' => config('cashier-chip.currency', 'MYR'), 'total' => 0],
                ])),
                'Rate limit exceeded. Please wait before making another charge.'
            );
        }

        $metadata = $this->billableMetadata($billable, $options['metadata'] ?? null);

        $currency = $options['currency'] ?? $billable->preferredCurrency();
        $currency = is_string($currency) && $currency !== ''
            ? mb_strtoupper($currency)
            : $billable->preferredCurrency();

        RedirectUrlValidator::assertValid($options['success_url'] ?? null, 'success_url');
        RedirectUrlValidator::assertValid($options['failure_url'] ?? null, 'failure_url');
        RedirectUrlValidator::assertValid($options['cancel_url'] ?? null, 'cancel_url');

        $builder = Cashier::chip()->purchase()
            ->currency($currency);
        $builder = IdempotencyKey::apply($builder, $options);

        $productName = $options['product_name'] ?? 'One-time charge';
        $builder->addProductCents($productName, $amount);

        $clientId = $billable->chipId();

        if ($clientId !== null) {
            $builder->clientId($clientId);
        } else {
            $builder->customer(
                email: $billable->chipEmail() ?? '',
                fullName: $billable->chipName()
            );
        }

        if (isset($options['success_url'])) {
            $builder->successUrl($options['success_url']);
        }

        if (isset($options['failure_url'])) {
            $builder->failureUrl($options['failure_url']);
        }

        if (isset($options['cancel_url'])) {
            $builder->cancelUrl($options['cancel_url']);
        }

        if (isset($options['reference'])) {
            $builder->reference($options['reference']);
        }

        if ($metadata !== []) {
            $builder->metadata($metadata);
        }

        $purchase = $builder->create();

        if ($onPurchaseCreated instanceof Closure) {
            $onPurchaseCreated($purchase);
        }

        if ($recurringToken) {
            $idempotencyKey = $options['idempotency_key'] ?? null;
            $purchase = Cashier::chip()->chargePurchase(
                $purchase->id,
                $recurringToken,
                is_string($idempotencyKey) && $idempotencyKey !== '' ? $idempotencyKey : null,
            );
        }

        $payment = new Payment($purchase);

        if ($recurringToken) {
            $payment->validate();
        }

        return $payment;
    }

    /**
     * @param  Model&BillableModel  $billable
     * @return array<string, mixed>
     */
    private function billableMetadata(Model $billable, mixed $metadata): array
    {
        $resolved = is_array($metadata) ? $metadata : [];

        $resolved['billable_type'] = $billable->getMorphClass();
        $resolved['billable_id'] = (string) $billable->getKey();

        return $resolved;
    }
}
