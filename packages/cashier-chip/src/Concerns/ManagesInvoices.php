<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Concerns;

use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Features\Subscriptions\Models\RenewalAttempt;
use AIArmada\CashierChip\Invoice\Invoice;
use AIArmada\CashierChip\Support\IdempotencyKey;
use AIArmada\CashierChip\Support\RedirectUrlValidator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use RuntimeException;
use Throwable;

trait ManagesInvoices
{
    /**
     * Stored tab items for later invoicing (in-memory).
     *
     * @var array<int, array{name: string, price: int, quantity: int}>
     */
    public array $tabs = [];

    /**
     * Get all of the invoices for the Billable model.
     *
     * Each invoice resolves one live CHIP purchase, so results are bounded;
     * pass null to explicitly opt out of the limit.
     *
     * @return Collection<int, Invoice>
     */
    public function invoices(?int $limit = 25): Collection
    {
        if (! $this->hasChipId()) {
            return collect();
        }

        $this->loadMissing('subscriptions.items', 'subscriptions.billable');

        $subscriptionIds = $this->subscriptions
            ->pluck('id')
            ->filter(fn (mixed $id): bool => $id !== null && $id !== '')
            ->map(fn (mixed $id): string => (string) $id)
            ->values()
            ->all();

        if ($subscriptionIds === [] || ($limit !== null && $limit <= 0)) {
            return collect();
        }

        $query = RenewalAttempt::query()
            ->whereIn('subscription_id', $subscriptionIds)
            ->whereNotNull('purchase_id')
            ->orderByDesc('completed_at')
            ->orderByDesc('created_at');

        if ($limit !== null) {
            $query->limit(max(1, $limit));
        }

        $seenPurchaseIds = [];

        $invoices = $query->get()
            ->map(function (RenewalAttempt $attempt) use (&$seenPurchaseIds): ?Invoice {
                $purchaseId = $attempt->purchase_id;

                if (! is_string($purchaseId) || $purchaseId === '' || isset($seenPurchaseIds[$purchaseId])) {
                    return null;
                }

                $seenPurchaseIds[$purchaseId] = true;

                try {
                    $purchase = Cashier::chip()->getPurchase($purchaseId);
                } catch (Throwable) {
                    return null;
                }

                return new Invoice($this, $purchase);
            })
            ->filter(fn (?Invoice $invoice): bool => $invoice instanceof Invoice)
            ->values();

        $sorted = $invoices->sortByDesc(
            fn (Invoice $invoice): int => $invoice->date()?->getTimestamp() ?? 0
        )->values();

        return $limit === null ? $sorted : $sorted->take($limit)->values();
    }

    /**
     * Get all of the invoices for the Billable model, including pending.
     *
     * @return Collection<int, Invoice>
     */
    public function invoicesIncludingPending(?int $limit = 25): Collection
    {
        return $this->invoices($limit);
    }

    public function findInvoice(string $invoiceId): ?Invoice
    {
        try {
            $purchase = Cashier::chip()->getPurchase($invoiceId);

            $purchaseClientId = $purchase->getClientId();
            $billableChipId = $this->chipId();

            if (! is_string($purchaseClientId)
                || mb_trim($purchaseClientId) === ''
                || ! is_string($billableChipId)
                || mb_trim($billableChipId) === ''
                || $purchaseClientId !== $billableChipId) {
                return null;
            }

            return new Invoice($this, $purchase);
        } catch (Throwable) {
            return null;
        }
    }

    public function upcomingInvoice(): ?Invoice
    {
        $subscription = $this->subscription();

        if (! $subscription) {
            return null;
        }

        return $subscription->upcomingInvoice();
    }

    /**
     * Add a single invoice item for the customer.
     *
     * @param  array<string, mixed>  $options
     */
    public function tab(string $name, int $amount, array $options = []): self
    {
        $quantity = (int) ($options['quantity'] ?? 1);

        $this->tabs[] = [
            'name' => $name,
            'price' => $amount,
            'quantity' => max(1, $quantity),
        ];

        return $this;
    }

    /**
     * Invoice the customer for the stored tab items.
     *
     * @param  array<string, mixed>  $options
     */
    public function invoice(array $options = []): Invoice
    {
        $tabs = $this->tabs;

        if (empty($tabs)) {
            throw new RuntimeException('No items to invoice.');
        }

        $total = collect($tabs)->sum(fn (array $tab): int => $tab['price'] * $tab['quantity']);
        Cashier::assertAmountWithinBounds($total);

        RedirectUrlValidator::assertValid($options['success_url'] ?? null, 'success_url');
        RedirectUrlValidator::assertValid($options['failure_url'] ?? null, 'failure_url');

        $builder = Cashier::chip()->purchase()
            ->currency($this->preferredCurrency());

        foreach ($tabs as $tab) {
            $builder->addProductCents($tab['name'], $tab['price'], $tab['quantity']);
        }

        $clientId = $this->chipId();

        if ($clientId !== null) {
            $builder->clientId($clientId);
        } else {
            $builder->customer(
                email: $this->chipEmail() ?? '',
                fullName: $this->chipName()
            );
        }

        if (isset($options['success_url'])) {
            $builder->successUrl($options['success_url']);
        }

        if (isset($options['failure_url'])) {
            $builder->failureUrl($options['failure_url']);
        }

        $builder = IdempotencyKey::apply($builder, $options);

        $purchase = $builder->create();

        $this->tabs = [];

        return new Invoice($this, $purchase);
    }

    /**
     * Create an invoice for the given price.
     *
     * @param  array<string, mixed>  $options
     */
    public function invoicePrice(string $price, int $quantity = 1, array $options = []): Invoice
    {
        return $this->tab($price, $options['price'] ?? 0, ['quantity' => $quantity])
            ->invoice($options);
    }

    /**
     * Create an invoice for the given amount.
     *
     * @param  array<string, mixed>  $options
     */
    public function invoiceFor(string $name, int $amount, array $options = []): Invoice
    {
        return $this->tab($name, $amount, $options)->invoice($options);
    }
}
