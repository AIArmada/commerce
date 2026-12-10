<?php

declare(strict_types=1);

use AIArmada\Docs\Contracts\DocumentLifecycle;
use AIArmada\Docs\Contracts\DocumentPaymentRecorder;
use AIArmada\Docs\Contracts\DocumentPdfPublisher;
use AIArmada\Docs\Contracts\DocumentVersions;
use AIArmada\Docs\Data\DocType;
use AIArmada\Docs\Features\Lifecycle\Actions\CalculateDocumentTotals;
use AIArmada\Docs\Features\Lifecycle\Actions\ManageDocumentRecords;
use AIArmada\Docs\Features\Numbering\Actions\SequenceManager;
use AIArmada\Docs\Features\Templates\Api\TemplatesApi;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\Numbering\DocumentNumberRegistry;
use AIArmada\Docs\Runtime\DocumentRendering;
use AIArmada\Docs\States\Draft;
use AIArmada\Docs\States\Paid;
use AIArmada\Docs\States\PartiallyPaid;
use AIArmada\Docs\States\Sent;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function docsManageRecords(DocumentNumberRegistry $numberRegistry, SequenceManager $sequenceManager): ManageDocumentRecords
{
    return new ManageDocumentRecords(
        $numberRegistry,
        $sequenceManager,
        new CalculateDocumentTotals,
        app(DocumentRendering::class),
        app(DocumentVersions::class),
        app(DocumentLifecycle::class),
        app(DocumentPdfPublisher::class),
        app(TemplatesApi::class),
    );
}

beforeEach(function (): void {
    $this->sequenceManager = new SequenceManager;
    $this->numberRegistry = new DocumentNumberRegistry;
    $this->service = docsManageRecords($this->numberRegistry, $this->sequenceManager);
});

test('can create a document from type', function (): void {
    $data = [
        'issue_date' => now(),
        'currency' => 'USD',
        'items' => [
            [
                'quantity' => 2,
                'unit_price_minor' => 100,
                'tax_amount_minor' => 10,
            ],
        ],
    ];

    $doc = $this->service->createFromType(DocType::Invoice, $data);

    expect($doc)
        ->toBeInstanceOf(Doc::class)
        ->doc_number->not->toBeNull()
        ->doc_type->toBe(DocType::Invoice->value)
        ->subtotal_minor->toBe(200)
        ->tax_amount_minor->toBe(10)
        ->total_minor->toBe(210);

    expect($doc->status->equals(Draft::class))->toBeTrue();

    expect($doc->versions)->toHaveCount(1);
    expect($doc->versions->first()->change_summary)->toBe('Initial creation');
});

test('can update a document', function (): void {
    $doc = Doc::factory()->create([
        'doc_number' => 'INV-OLD',
        'subtotal_minor' => 100,
        'total_minor' => 110,
    ]);

    $data = [
        'notes' => 'Updated notes',
        'items' => [
            [
                'quantity' => 1,
                'unit_price_minor' => 200,
                'tax_amount_minor' => 20,
            ],
        ],
    ];

    $updatedDoc = $this->service->update($doc, $data);

    expect($updatedDoc->fresh())
        ->notes->toBe('Updated notes')
        ->subtotal_minor->toBe(200)
        ->total_minor->toBe(220);

    expect($doc->versions)->toHaveCount(1);
    expect($doc->versions->last()->change_summary)->toBe('Document updated');
});

test('can calculate totals', function (): void {
    $items = [
        [
            'quantity' => 2,
            'unit_price_minor' => 50,
            'tax_amount_minor' => 5,
        ],
        [
            'quantity' => 1,
            'unit_price_minor' => 100,
            'tax_amount_minor' => 10,
        ],
    ];

    $totals = $this->service->calculateTotals($items, 10);

    expect($totals['subtotal_minor'])->toBe(200)
        ->and($totals['tax_amount_minor'])->toBe(15)
        ->and($totals['total_minor'])->toBe(205);
});

test('can record payment', function (): void {
    $doc = Doc::factory()->create([
        'total_minor' => 100,
        'status' => Sent::class,
    ]);

    $paymentId = app(DocumentPaymentRecorder::class)->record((string) $doc->getKey(), [
        'amount_minor' => 50,
        'payment_method' => 'bank_transfer',
        'reference' => 'REF123',
    ]);
    $payment = $doc->payments()->findOrFail($paymentId);

    expect($payment->amount_minor)->toBe(50);
    expect($doc->fresh()->status->equals(PartiallyPaid::class))->toBeTrue();

    app(DocumentPaymentRecorder::class)->record((string) $doc->getKey(), [
        'amount_minor' => 50,
        'payment_method' => 'bank_transfer',
    ]);

    expect($doc->fresh()->status->equals(Paid::class))->toBeTrue();
});

test('can clone a document', function (): void {
    $original = Doc::factory()->create([
        'doc_type' => DocType::Invoice,
        'currency' => 'USD',
        'items' => [['name' => 'Item 1', 'quantity' => 1, 'unit_price_minor' => 100]],
    ]);

    $clone = $this->service->clone($original);

    expect($clone->currency)->toBe('USD')
        ->and($clone->doc_number)->not->toBe($original->doc_number)
        ->and($clone->metadata['cloned_from'])->toBe($original->id);
});

test('can convert a document', function (): void {
    $source = Doc::factory()->create([
        'doc_type' => DocType::Quotation,
        'doc_number' => 'QUO-123',
        'subtotal_minor' => 100,
        'tax_amount_minor' => 10,
        'discount_amount_minor' => 0,
        'total_minor' => 110,
        'items' => [['name' => 'Item 1', 'quantity' => 1, 'unit_price_minor' => 100]],
    ]);

    $converted = $this->service->convert($source, DocType::Invoice);

    expect($converted)
        ->toBeInstanceOf(Doc::class)
        ->doc_type->toBe(DocType::Invoice->value)
        ->subtotal_minor->toBe(100)
        ->tax_amount_minor->toBe(10)
        ->total_minor->toBe(110)
        ->metadata->toHaveKey('converted_from')
        ->metadata->converted_from->doc_number->toBe('QUO-123');
});

test('preserves document financial terms after a partial payment while allowing notes', function (): void {
    $doc = Doc::factory()->create([
        'status' => Sent::class,
        'currency' => 'MYR',
        'subtotal_minor' => 100,
        'tax_amount_minor' => 0,
        'discount_amount_minor' => 0,
        'total_minor' => 100,
        'items' => [['quantity' => 1, 'unit_price_minor' => 100]],
    ]);

    app(DocumentPaymentRecorder::class)->record((string) $doc->getKey(), [
        'amount_minor' => 50,
        'payment_method' => 'bank_transfer',
    ]);

    foreach ([
        ['currency' => 'USD'],
        ['items' => [['quantity' => 1, 'unit_price_minor' => 20]]],
        ['discount_amount_minor' => 75],
    ] as $changes) {
        expect(fn () => $this->service->update($doc, $changes))
            ->toThrow(InvalidArgumentException::class, 'Document financial terms cannot change');
    }

    $updated = $this->service->update($doc, [
        'currency' => 'MYR',
        'items' => $doc->items,
        'discount_amount_minor' => 0,
        'notes' => 'Payment reference confirmed.',
    ]);

    expect($updated->currency)->toBe('MYR')
        ->and($updated->total_minor)->toBe(100)
        ->and($updated->notes)->toBe('Payment reference confirmed.')
        ->and($updated->status->equals(PartiallyPaid::class))->toBeTrue();
});

test('cloning and converting itemless documents preserve their financial snapshot', function (): void {
    $source = Doc::factory()->create([
        'doc_type' => DocType::Quotation,
        'currency' => 'MYR',
        'items' => [],
        'subtotal_minor' => 1000,
        'tax_amount_minor' => 60,
        'discount_amount_minor' => 100,
        'total_minor' => 960,
    ]);

    $source->total_minor = 1;

    foreach ([$this->service->clone($source), $this->service->convert($source, DocType::Invoice)] as $copy) {
        expect($copy->subtotal_minor)->toBe(1000)
            ->and($copy->tax_amount_minor)->toBe(60)
            ->and($copy->discount_amount_minor)->toBe(100)
            ->and($copy->total_minor)->toBe(960)
            ->and($copy->items)->toBe([])
            ->and($copy->status->equals(Draft::class))->toBeTrue();
    }
});

test('typed creation validates line currencies against the resolved document default', function (): void {
    config()->set('docs.types.invoice.defaults.currency', 'JPY');

    expect(fn () => $this->service->createFromType(DocType::Invoice, [
        'items' => [['quantity' => 1, 'unit_price_minor' => 100, 'currency' => 'MYR']],
    ]))->toThrow(InvalidArgumentException::class, 'currency does not match');

    $doc = $this->service->createFromType(DocType::Invoice, [
        'items' => [['quantity' => 1, 'unit_price_minor' => 100, 'currency' => 'JPY']],
    ]);

    expect($doc->currency)->toBe('JPY')
        ->and($doc->total_minor)->toBe(100);
});

test('typed draft creation cannot inject lifecycle timestamps', function (): void {
    $doc = $this->service->createFromType(DocType::Invoice, [
        'status' => Paid::class,
        'paid_at' => now(),
        'sent_at' => now(),
        'cancelled_at' => now(),
        'refunded_at' => now(),
        'overdue_at' => now(),
    ]);

    expect($doc->fresh()->status)->toBeInstanceOf(Draft::class)
        ->and($doc->paid_at)->toBeNull()
        ->and($doc->sent_at)->toBeNull()
        ->and($doc->cancelled_at)->toBeNull()
        ->and($doc->refunded_at)->toBeNull()
        ->and($doc->overdue_at)->toBeNull();
});

test('typed creation preserves itemless header amounts when an empty item list is supplied', function (): void {
    $doc = $this->service->createFromType(DocType::Invoice, [
        'items' => [],
        'subtotal_minor' => 1000,
        'tax_amount_minor' => 60,
        'discount_amount_minor' => 100,
        'total_minor' => 960,
    ]);

    expect($doc->fresh()->subtotal_minor)->toBe(1000)
        ->and($doc->tax_amount_minor)->toBe(60)
        ->and($doc->discount_amount_minor)->toBe(100)
        ->and($doc->total_minor)->toBe(960);
});

test('typed creation rejects conflicting or invalid supplied line totals', function (): void {
    $data = [
        'items' => [['quantity' => 2, 'unit_price_minor' => 100, 'tax_amount_minor' => 10]],
    ];

    foreach (['subtotal_minor' => 100, 'tax_amount_minor' => 0, 'total_minor' => 1] as $field => $amount) {
        expect(fn () => $this->service->createFromType(DocType::Invoice, array_merge($data, [$field => $amount])))
            ->toThrow(InvalidArgumentException::class, 'does not match');
    }

    expect(fn () => $this->service->createFromType(DocType::Invoice, array_merge($data, ['total_minor' => '210'])))
        ->toThrow(InvalidArgumentException::class, 'non-negative integer');

    $doc = $this->service->createFromType(DocType::Invoice, array_merge($data, [
        'subtotal_minor' => 200,
        'tax_amount_minor' => 10,
        'total_minor' => 210,
    ]));

    expect($doc->total_minor)->toBe(210);
});
