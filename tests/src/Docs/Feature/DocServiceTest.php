<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Docs\Contracts\DocumentLifecycle;
use AIArmada\Docs\Contracts\DocumentPaymentRecorder;
use AIArmada\Docs\Data\DocData;
use AIArmada\Docs\Features\Templates\Models\DocTemplate;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\Runtime\DocumentRecords;
use AIArmada\Docs\States\DocStatus;
use AIArmada\Docs\States\Draft;
use AIArmada\Docs\States\Paid;
use AIArmada\Docs\States\Pending;
use AIArmada\Docs\States\Refunded;
use AIArmada\Docs\States\Sent;
use AIArmada\Docs\Support\TemplateBlockRegistry;
use Illuminate\Validation\ValidationException;

test('default strategy respects numbering format overrides', function (): void {
    $service = app(DocumentRecords::class);
    $originalFormat = config('docs.numbering.format');
    $originalPrefix = config('docs.types.invoice.numbering.prefix');

    config()->set('docs.numbering.format', [
        'year_format' => 'Y',
        'separator' => '/',
        'suffix_length' => 4,
    ]);
    config()->set('docs.types.invoice.numbering.prefix', 'BILL');

    try {
        $number = $service->generateNumber('invoice');

        expect($number)
            ->toBeString()
            ->toMatch('/^BILL\d{4}\/[A-Z0-9]{4}$/');
    } finally {
        config()->set('docs.numbering.format', $originalFormat);
        config()->set('docs.types.invoice.numbering.prefix', $originalPrefix);
    }
});

test('it can create a doc', function (): void {
    $service = app(DocumentRecords::class);

    $doc = $service->create(DocData::from([
        'doc_type' => 'invoice',
        'items' => [
            [
                'name' => 'Product A',
                'quantity' => 2,
                'unit_price_minor' => 100,
            ],
            [
                'name' => 'Product B',
                'quantity' => 1,
                'unit_price_minor' => 50,
            ],
        ],
        'customer_data' => [
            'name' => 'John Doe',
            'email' => 'john@example.com',
        ],
    ]));

    expect($doc)
        ->toBeInstanceOf(Doc::class)
        ->and($doc->doc_number)->toBeString()
        ->and($doc->doc_type)->toBe('invoice')
        ->and($doc->status->equals(Draft::class))->toBeTrue()
        ->and($doc->subtotal_minor)->toBe(250)
        ->and($doc->total_minor)->toBe(250)
        ->and($doc->items)->toBeArray()->toHaveCount(2);
});

test('it calculates totals correctly', function (): void {
    $service = app(DocumentRecords::class);

    $doc = $service->create(DocData::from([
        'items' => [
            ['name' => 'Item 1', 'quantity' => 2, 'unit_price_minor' => 50],
            ['name' => 'Item 2', 'quantity' => 3, 'unit_price_minor' => 30],
        ],
        'tax_rate_basis_points' => 600,
        'discount_amount_minor' => 10,
    ]));

    expect($doc->subtotal_minor)->toBe(190)
        ->and($doc->tax_amount_minor)->toBe(11)
        ->and($doc->discount_amount_minor)->toBe(10)
        ->and($doc->total_minor)->toBe(191);
});

test('it applies the configured decimal tax rate', function (): void {
    $originalTaxRate = config('docs.defaults.tax_rate');
    config()->set('docs.defaults.tax_rate', 0.06);

    try {
        $doc = app(DocumentRecords::class)->create(DocData::from([
            'items' => [['name' => 'Taxable item', 'quantity' => 1, 'unit_price_minor' => 100]],
        ]));

        expect($doc->tax_amount_minor)->toBe(6)
            ->and($doc->total_minor)->toBe(106);
    } finally {
        config()->set('docs.defaults.tax_rate', $originalTaxRate);
    }
});

test('it can update doc status', function (): void {
    $service = app(DocumentRecords::class);

    $doc = $service->create(DocData::from([
        'items' => [['name' => 'Item', 'quantity' => 1, 'unit_price_minor' => 100]],
    ]));

    expect($doc->status->equals(Draft::class))->toBeTrue();

    $service->updateStatus($doc, Paid::class, 'Payment received');

    $doc->refresh();
    expect($doc->status->equals(Paid::class))->toBeTrue();

    $history = $doc->statusHistories()->first();
    expect($history)
        ->not->toBeNull()
        ->and($history->status->equals(Paid::class))->toBeTrue()
        ->and($history->notes)->toBe('Payment received');
});

test('it can mark doc as paid', function (): void {
    $service = app(DocumentRecords::class);

    $doc = $service->create(DocData::from([
        'items' => [['name' => 'Item', 'quantity' => 1, 'unit_price_minor' => 100]],
    ]));

    expect($doc->isPaid())->toBeFalse();

    app(DocumentLifecycle::class)->markSent([(string) $doc->getKey()]);
    app(DocumentLifecycle::class)->markPaid((string) $doc->getKey());
    $doc->refresh();

    expect($doc->isPaid())->toBeTrue()
        ->and($doc->status->equals(Paid::class))->toBeTrue()
        ->and($doc->paid_at)->not->toBeNull();
});

test('it records the refunded timestamp through the canonical status transition', function (): void {
    $doc = app(DocumentRecords::class)->create(DocData::from([
        'status' => Paid::class,
        'items' => [['name' => 'Refundable item', 'quantity' => 1, 'unit_price_minor' => 100]],
    ]));

    app(DocumentRecords::class)->updateStatus($doc, Refunded::class);

    expect($doc->fresh()->status->equals(Refunded::class))->toBeTrue()
        ->and($doc->fresh()->refunded_at)->not->toBeNull();
});

test('it can check if doc is overdue', function (): void {
    $service = app(DocumentRecords::class);

    $doc = $service->create(DocData::from([
        'items' => [['name' => 'Item', 'quantity' => 1, 'unit_price_minor' => 100]],
        'due_date' => now()->subDay(),
    ]));

    app(DocumentLifecycle::class)->markSent([(string) $doc->getKey()]);
    $doc->refresh();
    expect($doc->isOverdue())->toBeTrue();

    app(DocumentLifecycle::class)->markPaid((string) $doc->getKey());
    $doc->refresh();
    expect($doc->isOverdue())->toBeFalse();
});

test('it uses default template when none specified', function (): void {
    DocTemplate::create([
        'name' => 'Test Default',
        'slug' => 'test-default',
        'doc_type' => 'invoice',
        'is_default' => true,
        'layout' => TemplateBlockRegistry::defaultLayout(),
    ]);

    $service = app(DocumentRecords::class);

    $doc = $service->create(DocData::from([
        'items' => [['name' => 'Item', 'quantity' => 1, 'unit_price_minor' => 100]],
    ]));

    expect($doc->template)->not->toBeNull()
        ->and($doc->template->slug)->toBe('test-default');
});

test('it can use custom template', function (): void {
    $template = DocTemplate::create([
        'name' => 'Custom Template',
        'slug' => 'custom',
        'doc_type' => 'invoice',
        'is_default' => false,
        'layout' => TemplateBlockRegistry::defaultLayout(),
    ]);

    $service = app(DocumentRecords::class);

    $doc = $service->create(DocData::from([
        'doc_template_id' => $template->id,
        'items' => [['name' => 'Item', 'quantity' => 1, 'unit_price_minor' => 100]],
    ]));

    expect($doc->template)->not->toBeNull()
        ->and($doc->template->slug)->toBe('custom');
});

test('it rejects templates from a different document type', function (): void {
    $template = DocTemplate::create([
        'name' => 'Quotation Template',
        'slug' => 'quotation-template',
        'doc_type' => 'quotation',
        'is_default' => false,
        'layout' => TemplateBlockRegistry::defaultLayout(),
    ]);

    expect(fn (): Doc => app(DocumentRecords::class)->create(DocData::from([
        'doc_type' => 'invoice',
        'doc_template_id' => $template->id,
        'items' => [['name' => 'Item', 'quantity' => 1, 'unit_price_minor' => 100]],
    ])))->toThrow(ValidationException::class);
});

test('it can check payable status', function (): void {
    expect(DocStatus::fromString(Pending::class)->isPayable())->toBeTrue()
        ->and(DocStatus::fromString(Sent::class)->isPayable())->toBeTrue()
        ->and(DocStatus::fromString(Paid::class)->isPayable())->toBeFalse()
        ->and(DocStatus::fromString(Draft::class)->isPayable())->toBeFalse();
});

test('it rejects payments above the outstanding balance', function (): void {
    $doc = Doc::factory()->create([
        'status' => Sent::class,
        'total_minor' => 100,
    ]);

    expect(fn (): mixed => app(DocumentPaymentRecorder::class)->record((string) $doc->getKey(), [
        'amount_minor' => 101,
        'payment_method' => 'bank_transfer',
    ]))->toThrow(InvalidArgumentException::class);

    expect($doc->fresh()->status->equals(Sent::class))->toBeTrue()
        ->and($doc->payments()->count())->toBe(0);
});

test('it honors owner auto-assign on create config', function (): void {
    config()->set('docs.owner.enabled', true);
    config()->set('docs.owner.auto_assign_on_create', false);

    $owner = User::query()->create([
        'name' => 'Owner Auto Assign Off',
        'email' => 'owner-auto-assign-off@example.test',
        'password' => bcrypt('password'),
    ]);

    $service = app(DocumentRecords::class);

    $doc = OwnerContext::withOwner($owner, function () use ($service): Doc {
        return $service->create(DocData::from([
            'doc_type' => 'invoice',
            'items' => [
                [
                    'name' => 'Owner Config Item',
                    'quantity' => 1,
                    'unit_price_minor' => 100,
                ],
            ],
            'customer_data' => [
                'name' => 'Config Customer',
                'email' => 'config-customer@example.test',
            ],
        ]));
    });

    expect($doc->owner_type)->toBeNull()
        ->and($doc->owner_id)->toBeNull();
});

test('it persists allocated line taxes without an explicit document tax total', function (): void {
    config()->set('docs.defaults.tax_rate', 0);

    $doc = app(DocumentRecords::class)->create(DocData::from([
        'items' => [
            ['name' => 'Taxed item', 'quantity' => 1, 'unit_price_minor' => 1000, 'tax_amount_minor' => 60],
        ],
    ]));

    expect($doc->tax_amount_minor)->toBe(60)
        ->and($doc->total_minor)->toBe(1060);
});

test('resubmitting unchanged items preserves document header tax', function (): void {
    $service = app(DocumentRecords::class);
    $items = [['name' => 'Taxable item', 'quantity' => 1, 'unit_price_minor' => 1000]];

    $doc = $service->create(DocData::from([
        'items' => $items,
        'tax_rate_basis_points' => 600,
    ]));

    $updated = $service->update($doc, [
        'items' => $items,
        'notes' => 'Updated notes',
        'discount_amount_minor' => 100,
    ]);

    expect($updated->subtotal_minor)->toBe(1000)
        ->and($updated->tax_amount_minor)->toBe(60)
        ->and($updated->total_minor)->toBe(960)
        ->and($updated->notes)->toBe('Updated notes');
});

test('changed items use the original header rate unless explicit line taxes override it', function (?int $rate): void {
    config(['docs.defaults.tax_rate' => 0.06]);
    $service = app(DocumentRecords::class);
    $item = ['name' => 'Taxable item', 'quantity' => 1, 'unit_price_minor' => 1000];
    $doc = $service->create(DocData::from([
        'items' => [$item],
        'tax_rate_basis_points' => $rate,
    ]));

    config(['docs.defaults.tax_rate' => 0.12]);
    $item['quantity'] = 2;
    $updated = $service->update($doc->refresh(), ['items' => [$item], 'discount_amount_minor' => 50]);
    $tax = $rate === null ? 120 : 160;
    expect($updated->tax_amount_minor)->toBe($tax)
        ->and($updated->total_minor)->toBe(1950 + $tax);

    $updated = $service->update($updated, ['items' => [$item + ['tax_amount_minor' => 0]]]);
    expect($updated->tax_amount_minor)->toBe(0)
        ->and($updated->total_minor)->toBe(1950);
})->with([null, 800]);
