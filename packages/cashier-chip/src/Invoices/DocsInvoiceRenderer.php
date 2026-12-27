<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Invoices;

use AIArmada\CashierChip\Contracts\InvoiceRenderer;
use AIArmada\CashierChip\Data\InvoiceRenderData;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\Runtime\DocumentRendering;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeImmutable;

class DocsInvoiceRenderer implements InvoiceRenderer
{
    public function __construct(
        protected DocumentRendering $renderer
    ) {}

    /**
     * Render the invoice as a PDF using the docs package without persisting a document.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $options
     */
    public function render(InvoiceRenderData $invoice, array $data = [], array $options = []): string
    {
        $doc = new Doc([
            'doc_number' => $invoice->number ?? $invoice->id,
            'doc_type' => 'invoice',
            'status' => $this->docStatus($invoice->status),
            'issue_date' => $this->date($invoice->date),
            'due_date' => $invoice->dueDate === null ? null : $this->date($invoice->dueDate),
            'subtotal_minor' => $invoice->totalMinor,
            'tax_amount_minor' => 0,
            'discount_amount_minor' => 0,
            'total_minor' => $invoice->totalMinor,
            'currency' => $invoice->currency,
            'items' => $this->items($invoice),
            'customer_data' => array_filter([
                'name' => $invoice->customerName,
                'email' => $invoice->customerEmail,
                'phone' => $invoice->customerPhone,
            ], static fn (mixed $value): bool => $value !== null && $value !== ''),
            'metadata' => array_merge($data, [
                'chip_purchase_id' => $invoice->id,
                'payment_status' => $invoice->status,
            ]),
        ]);

        if (OwnerScopeConfigFactory::fromConfig('docs.owner')->enabled) {
            $owner = OwnerContext::resolve();

            if ($owner !== null) {
                $doc->assignOwner($owner);
            }
        }

        return $this->renderer->renderPdf($doc);
    }

    public function paperSize(): string
    {
        return config('cashier-chip.invoices.paper', 'A4');
    }

    private function date(?DateTimeImmutable $date): CarbonInterface
    {
        return $date === null ? CarbonImmutable::now() : CarbonImmutable::instance($date);
    }

    private function docStatus(?string $status): string
    {
        return match (mb_strtolower(mb_trim((string) $status))) {
            'paid', 'cleared', 'settled' => 'paid',
            'created' => 'draft',
            'sent', 'viewed' => 'sent',
            'overdue' => 'overdue',
            'cancelled', 'error', 'blocked', 'expired', 'released' => 'cancelled',
            'refunded' => 'refunded',
            default => 'pending',
        };
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function items(InvoiceRenderData $invoice): array
    {
        return array_map(static fn (array $item): array => array_filter([
            'name' => $item['name'] !== '' ? $item['name'] : $item['description'],
            'description' => $item['description'],
            'quantity' => $item['quantity'],
            'unit_price_minor' => $item['unit_price_minor'],
        ], static fn (mixed $value): bool => $value !== ''), $invoice->items);
    }
}
