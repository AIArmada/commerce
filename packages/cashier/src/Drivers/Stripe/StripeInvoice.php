<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Drivers\Stripe;

use AIArmada\Cashier\Contracts\InvoiceContract;
use AIArmada\Cashier\Contracts\InvoiceLineItemContract;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Laravel\Cashier\Invoice;
use Stripe\Invoice as StripeInvoiceObject;
use UnexpectedValueException;

/**
 * Wrapper for Stripe invoice.
 */
class StripeInvoice implements InvoiceContract
{
    protected StripeInvoiceObject | Invoice $invoice;

    public function __construct(StripeInvoiceObject | Invoice $invoice)
    {
        $this->invoice = $invoice;
    }

    public function id(): string
    {
        return $this->getStripeInvoice()->id;
    }

    public function gateway(): string
    {
        return 'stripe';
    }

    public function number(): ?string
    {
        return $this->getStripeInvoice()->number;
    }

    public function date(): CarbonInterface
    {
        return CarbonImmutable::createFromTimestamp($this->getStripeInvoice()->created);
    }

    public function dueDate(): ?CarbonInterface
    {
        $dueDate = $this->getStripeInvoice()->due_date;

        return $dueDate ? CarbonImmutable::createFromTimestamp($dueDate) : null;
    }

    public function status(): string
    {
        return $this->getStripeInvoice()->status ?? throw new UnexpectedValueException('Stripe invoice has no status.');
    }

    /**
     * Get the total amount in cents.
     */
    public function rawTotal(): int
    {
        return $this->getStripeInvoice()->total;
    }

    public function total(): string
    {
        if ($this->invoice instanceof Invoice) {
            return $this->invoice->total();
        }

        return $this->formatAmount($this->rawTotal());
    }

    /**
     * Get the subtotal in cents.
     */
    public function rawSubtotal(): int
    {
        return $this->getStripeInvoice()->subtotal;
    }

    public function subtotal(): string
    {
        if ($this->invoice instanceof Invoice) {
            return $this->invoice->subtotal();
        }

        return $this->formatAmount($this->rawSubtotal());
    }

    /**
     * Get the tax amount in cents.
     */
    public function rawTax(): int
    {
        return $this->getStripeInvoice()->tax ?? 0;
    }

    public function tax(): string
    {
        if ($this->invoice instanceof Invoice) {
            return $this->invoice->tax();
        }

        return $this->formatAmount($this->rawTax());
    }

    public function currency(): string
    {
        return mb_strtoupper($this->getStripeInvoice()->currency);
    }

    /**
     * Get the invoice line items.
     *
     * @return Collection<int, InvoiceLineItemContract>
     */
    public function items(): Collection
    {
        $stripeInvoice = $this->getStripeInvoice();

        $data = $stripeInvoice->lines->data;

        $items = collect($data)
            ->map(static fn ($item): InvoiceLineItemContract => new StripeInvoiceLineItem($item))
            ->values();

        /** @var Collection<int, InvoiceLineItemContract> $items */
        return $items;
    }

    public function isPaid(): bool
    {
        return $this->getStripeInvoice()->status === 'paid';
    }

    /**
     * Determine if the invoice is open/pending.
     */
    public function isOpen(): bool
    {
        return $this->getStripeInvoice()->status === 'open';
    }

    public function isVoid(): bool
    {
        return $this->getStripeInvoice()->status === 'void';
    }

    public function isDraft(): bool
    {
        return $this->getStripeInvoice()->status === 'draft';
    }

    public function customer(): mixed
    {
        return $this->getStripeInvoice()->customer;
    }

    public function customerId(): ?string
    {
        $customer = $this->customer();
        $id = is_string($customer) ? $customer : data_get($customer, 'id');

        return is_string($id) && $id !== '' ? $id : null;
    }

    public function hostedUrl(): ?string
    {
        return $this->getStripeInvoice()->hosted_invoice_url;
    }

    public function pdfUrl(): ?string
    {
        return $this->getStripeInvoice()->invoice_pdf;
    }

    public function asGatewayInvoice(): StripeInvoiceObject
    {
        return $this->getStripeInvoice();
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
            'pdf_url' => $this->pdfUrl(),
        ];
    }

    public function toJson($options = 0): string
    {
        return json_encode($this->toArray(), $options | JSON_THROW_ON_ERROR);
    }

    protected function getStripeInvoice(): StripeInvoiceObject
    {
        if ($this->invoice instanceof Invoice) {
            return $this->invoice->asStripeInvoice();
        }

        return $this->invoice;
    }

    protected function formatAmount(int $amount): string
    {
        return MoneyFormatter::formatMinorWithCode($amount, $this->currency());
    }
}
