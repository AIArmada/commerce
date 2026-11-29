<?php

declare(strict_types=1);

use AIArmada\CashierChip\Data\InvoiceRenderData;
use AIArmada\CashierChip\Invoices\DocsInvoiceRenderer;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\Runtime\DocumentRendering;

afterEach(function (): void {
    Mockery::close();
});

it('renders cashier invoices repeatedly without persisting a duplicate document', function (): void {
    $renderer = Mockery::mock(DocumentRendering::class);
    $renderer->shouldReceive('renderPdf')
        ->twice()
        ->withArgs(static fn (Doc $doc): bool => $doc->exists === false
            && $doc->doc_number === 'INV-CHIP-1'
            && $doc->doc_type === 'invoice')
        ->andReturn('pdf-bytes');

    $invoice = new InvoiceRenderData(
        id: 'pur_chip_1',
        number: 'INV-CHIP-1',
        date: new DateTimeImmutable('2026-01-01'),
        dueDate: new DateTimeImmutable('2026-01-31'),
        totalMinor: 1234,
        currency: 'MYR',
        customerName: 'Cashier Customer',
        customerEmail: 'cashier@example.test',
        customerPhone: null,
        status: 'paid',
        items: [[
            'name' => 'Subscription',
            'description' => 'Subscription',
            'quantity' => 1,
            'unit_price_minor' => 1234,
        ]],
    );

    $docsRenderer = new DocsInvoiceRenderer($renderer);

    expect($docsRenderer->render($invoice))->toBe('pdf-bytes')
        ->and($docsRenderer->render($invoice))->toBe('pdf-bytes')
        ->and(Doc::query()->count())->toBe(0);
});
