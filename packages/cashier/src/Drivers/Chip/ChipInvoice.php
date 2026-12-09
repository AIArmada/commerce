<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Drivers\Chip;

use AIArmada\Cashier\Contracts\InvoiceContract;
use AIArmada\Cashier\Contracts\InvoiceLineItemContract;
use AIArmada\Chip\Contracts\PurchaseStatus;
use AIArmada\Chip\Data\ProductData;
use AIArmada\Chip\Data\PurchaseData;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class ChipInvoice implements InvoiceContract
{
    public function __construct(
        protected PurchaseData $purchase
    ) {}

    public function id(): string
    {
        return $this->purchase->id;
    }

    public function gateway(): string
    {
        return 'chip';
    }

    public function number(): ?string
    {
        return $this->purchase->purchase->notes ?? $this->purchase->notes ?? $this->purchase->id;
    }

    public function date(): CarbonImmutable
    {
        return CarbonImmutable::createFromInterface($this->purchase->getCreatedAt());
    }

    public function dueDate(): ?CarbonImmutable
    {
        $dueDate = $this->purchase->getDueDate();

        return $dueDate === null ? null : CarbonImmutable::createFromInterface($dueDate);
    }

    public function status(): string
    {
        return $this->purchase->status;
    }

    public function rawTotal(): int
    {
        return $this->purchase->purchase->getTotalInCents();
    }

    public function total(): string
    {
        return MoneyFormatter::formatMinorWithCode($this->rawTotal(), $this->currency());
    }

    public function rawSubtotal(): int
    {
        $subtotalOverride = $this->purchase->purchase->subtotal_override;

        if ($subtotalOverride !== null) {
            return (int) $subtotalOverride->getAmount();
        }

        return $this->purchase->purchase->getSubtotalInCents();
    }

    public function subtotal(): string
    {
        return MoneyFormatter::formatMinorWithCode($this->rawSubtotal(), $this->currency());
    }

    public function rawTax(): int
    {
        return (int) ($this->purchase->purchase->total_tax_override?->getAmount() ?? 0);
    }

    public function tax(): string
    {
        return MoneyFormatter::formatMinorWithCode($this->rawTax(), $this->currency());
    }

    public function currency(): string
    {
        return mb_strtoupper($this->purchase->purchase->currency);
    }

    /**
     * Get the invoice line items.
     *
     * @return list<InvoiceLineItemContract>
     */
    public function items(): array
    {
        $products = $this->purchase->purchase->products;

        $items = collect($products)
            ->values()
            ->map(static function (ProductData $product, int $index): InvoiceLineItemContract {
                return new ChipInvoiceLineItem($product, $index);
            });

        /** @var Collection<int, InvoiceLineItemContract> $items */
        return array_values($items->all());
    }

    public function isPaid(): bool
    {
        return $this->purchaseStatus()->isSuccessful();
    }

    public function isOpen(): bool
    {
        return in_array($this->purchaseStatus(), [
            PurchaseStatus::CREATED,
            PurchaseStatus::SENT,
            PurchaseStatus::VIEWED,
            PurchaseStatus::OVERDUE,
            PurchaseStatus::PENDING_EXECUTE,
            PurchaseStatus::PENDING_CHARGE,
            PurchaseStatus::PENDING_CAPTURE,
            PurchaseStatus::PENDING_RELEASE,
            PurchaseStatus::PENDING_REFUND,
        ], true);
    }

    public function isVoid(): bool
    {
        return in_array($this->purchaseStatus(), [
            PurchaseStatus::CANCELLED,
            PurchaseStatus::RELEASED,
            PurchaseStatus::EXPIRED,
            PurchaseStatus::ERROR,
            PurchaseStatus::BLOCKED,
        ], true);
    }

    public function isDraft(): bool
    {
        return false;
    }

    public function customer(): mixed
    {
        return $this->purchase->client;
    }

    public function customerId(): ?string
    {
        return $this->purchase->getClientId();
    }

    public function hostedUrl(): ?string
    {
        return $this->purchase->getCheckoutUrl();
    }

    public function pdfUrl(): ?string
    {
        return null;
    }

    public function asGatewayInvoice(): PurchaseData
    {
        return $this->purchase;
    }

    private function purchaseStatus(): PurchaseStatus
    {
        return PurchaseStatus::from($this->purchase->status);
    }

    /**
     * Convert to array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id(),
            'gateway' => $this->gateway(),
            'number' => $this->number(),
            'status' => $this->status(),
            'currency' => $this->currency(),
            'total' => $this->total(),
            'raw_total' => $this->rawTotal(),
            'subtotal' => $this->subtotal(),
            'raw_subtotal' => $this->rawSubtotal(),
            'tax' => $this->tax(),
            'raw_tax' => $this->rawTax(),
            'is_paid' => $this->isPaid(),
            'is_open' => $this->isOpen(),
            'date' => $this->date()->toIso8601String(),
            'due_date' => $this->dueDate()?->toIso8601String(),
            'hosted_url' => $this->hostedUrl(),
        ];
    }

    public function toJson(int $options = 0): string
    {
        return json_encode($this->toArray(), $options | JSON_THROW_ON_ERROR);
    }
}
