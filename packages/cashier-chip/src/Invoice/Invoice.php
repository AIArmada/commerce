<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Invoice;

use AIArmada\CashierChip\Billing\BillableModel;
use AIArmada\CashierChip\Contracts\InvoiceRenderer;
use AIArmada\CashierChip\Data\InvoiceRenderData;
use AIArmada\Chip\Data\ProductData;
use AIArmada\Chip\Data\PurchaseData;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Jsonable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use JsonSerializable;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * @implements Arrayable<string, mixed>
 */
class Invoice implements Arrayable, Jsonable, JsonSerializable
{
    /** @phpstan-var Model&BillableModel */
    protected Model $owner;

    protected PurchaseData $purchase;

    /**
     * @phpstan-param Model&BillableModel $owner
     */
    public function __construct(Model $owner, PurchaseData $purchase)
    {
        $this->owner = $owner;
        $this->purchase = $purchase;
    }

    public function id(): string
    {
        return $this->purchase->id;
    }

    public function number(): ?string
    {
        return $this->purchase->reference ?? $this->purchase->id;
    }

    public function date(): ?CarbonImmutable
    {
        return $this->purchase->getCreatedAt();
    }

    public function dueDate(): ?CarbonImmutable
    {
        return $this->purchase->getDueDate();
    }

    public function currency(): string
    {
        return $this->purchase->getCurrency();
    }

    /**
     * Get the raw total amount in cents.
     */
    public function rawTotal(): int
    {
        return $this->purchase->getAmountInCents();
    }

    public function total(): string
    {
        return $this->formatAmount($this->rawTotal());
    }

    public function subtotal(): string
    {
        // CHIP doesn't separate tax, so subtotal equals total
        return $this->total();
    }

    public function hasTax(): bool
    {
        return false;
    }

    public function tax(): string
    {
        return $this->formatAmount(0);
    }

    public function hasDiscount(): bool
    {
        return false;
    }

    public function discount(): string
    {
        return $this->formatAmount(0);
    }

    /**
     * @return Collection<int, InvoiceLineItem>
     */
    public function invoiceItems(): Collection
    {
        $products = $this->purchase->purchase->products;

        return collect($products)->map(function (ProductData $product, int $index) {
            return new InvoiceLineItem($this, $product, $index);
        });
    }

    public function status(): ?string
    {
        return $this->purchase->status;
    }

    public function paid(): bool
    {
        return $this->purchase->isPaid();
    }

    /**
     * Determine if the invoice is paid (alias for consistency with Stripe).
     */
    public function isPaid(): bool
    {
        return $this->paid();
    }

    public function open(): bool
    {
        return $this->purchase->isPending();
    }

    /**
     * Determine if the invoice is open (alias for consistency with Stripe).
     */
    public function isOpen(): bool
    {
        return $this->open();
    }

    public function voided(): bool
    {
        return $this->purchase->isCancelled() || $this->purchase->status === 'released';
    }

    /**
     * Determine if the invoice is void (alias for consistency with Stripe).
     */
    public function isVoid(): bool
    {
        return $this->voided();
    }

    public function isDraft(): bool
    {
        return $this->purchase->status === 'created';
    }

    public function isUncollectible(): bool
    {
        return $this->purchase->hasError() || $this->purchase->status === 'expired';
    }

    public function amountDue(): string
    {
        return $this->formatAmount($this->rawAmountDue());
    }

    public function rawAmountDue(): int
    {
        if ($this->isPaid()) {
            return 0;
        }

        return $this->rawTotal();
    }

    public function amountPaid(): string
    {
        return $this->formatAmount($this->rawAmountPaid());
    }

    public function rawAmountPaid(): int
    {
        if ($this->isPaid()) {
            return $this->rawTotal();
        }

        return 0;
    }

    public function checkoutUrl(): ?string
    {
        return $this->purchase->checkout_url;
    }

    public function customerName(): ?string
    {
        return $this->purchase->client->full_name
            ?? $this->owner->chipName()
            ?? null;
    }

    public function customerEmail(): ?string
    {
        return $this->purchase->client->email
            ?? $this->owner->chipEmail()
            ?? null;
    }

    public function customerPhone(): ?string
    {
        return $this->purchase->client->phone ?? null;
    }

    /**
     * @phpstan-return Model&BillableModel
     */
    public function owner(): Model
    {
        return $this->owner;
    }

    public function asChipPurchase(): PurchaseData
    {
        return $this->purchase;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function view(array $data = []): View
    {
        return \Illuminate\Support\Facades\View::make('cashier-chip::invoice', array_merge($data, [
            'invoice' => $this,
            'owner' => $this->owner,
        ]));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function pdf(array $data = []): string
    {
        $renderer = app(InvoiceRenderer::class);

        /** @var mixed $renderer */
        if (! $renderer instanceof InvoiceRenderer) {
            throw new RuntimeException(
                'An invoice renderer is required. Please install dompdf/dompdf or configure a custom renderer.'
            );
        }

        return $renderer->render(new InvoiceRenderData(
            id: $this->id(),
            number: $this->number(),
            date: $this->date(),
            dueDate: $this->dueDate(),
            totalMinor: $this->rawTotal(),
            currency: $this->currency(),
            customerName: $this->customerName(),
            customerEmail: $this->customerEmail(),
            customerPhone: $this->customerPhone(),
            status: $this->status(),
            items: array_values($this->invoiceItems()->map(fn (InvoiceLineItem $item): array => [
                'name' => $item->description(),
                'description' => $item->description(),
                'quantity' => $item->quantity(),
                'unit_price_minor' => $item->unitPrice(),
            ])->all()),
        ), $data, [
            'paper' => config('cashier-chip.invoices.paper', 'A4'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function download(array $data = []): Response
    {
        $filename = $this->safeFilename('invoice-' . ($this->number() ?? $this->id()));

        return new Response($this->pdf($data), 200, [
            'Content-Description' => 'File Transfer',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Content-Transfer-Encoding' => 'binary',
            'Content-Type' => 'application/pdf',
            'X-Vapor-Base64-Encode' => 'True',
        ]);
    }

    /**
     * Create an invoice download response for inline display.
     *
     * @param  array<string, mixed>  $data
     */
    public function downloadAs(string $filename, array $data = []): Response
    {
        return new Response($this->pdf($data), 200, [
            'Content-Description' => 'File Transfer',
            'Content-Disposition' => 'attachment; filename="' . $this->safeFilename($filename) . '"',
            'Content-Transfer-Encoding' => 'binary',
            'Content-Type' => 'application/pdf',
            'X-Vapor-Base64-Encode' => 'True',
        ]);
    }

    /**
     * Sanitize a download filename so attacker-influenced purchase
     * references cannot break out of the Content-Disposition header.
     */
    private function safeFilename(string $name): string
    {
        $stripped = preg_replace('/\.pdf$/i', '', mb_trim($name));
        $base = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $stripped) ?: 'invoice';
        $base = mb_trim($base, '-_');

        if ($base === '') {
            $base = 'invoice';
        }

        return mb_substr($base, 0, 120) . '.pdf';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id(),
            'number' => $this->number(),
            'date' => $this->date()?->toIso8601String(),
            'due_date' => $this->dueDate()?->toIso8601String(),
            'currency' => $this->currency(),
            'total' => $this->total(),
            'subtotal' => $this->subtotal(),
            'tax' => $this->tax(),
            'discount' => $this->discount(),
            'status' => $this->status(),
            'paid' => $this->paid(),
            'checkout_url' => $this->checkoutUrl(),
            'customer_name' => $this->customerName(),
            'customer_email' => $this->customerEmail(),
            'items' => $this->invoiceItems()->toArray(),
        ];
    }

    /**
     * @param  int  $options
     */
    public function toJson($options = 0): string
    {
        return json_encode($this->jsonSerialize(), $options | JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    protected function formatAmount(int $amount): string
    {
        return MoneyFormatter::formatMinor($amount, $this->currency());
    }
}
