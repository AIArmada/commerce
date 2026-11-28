<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\TestCase;
use AIArmada\Docs\Enums\DocPaymentStatus;
use AIArmada\Docs\Features\Payments\Models\DocPayment;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\States\DocStatus;
use AIArmada\Docs\States\Paid;
use AIArmada\FilamentDocs\Exports\DocExporter;
use Filament\Actions\Exports\Models\Export;

uses(TestCase::class);

it('exports formatted column values for a doc record', function (): void {
    $doc = Doc::factory()->create([
        'doc_type' => 'invoice',
        'status' => Paid::class,
        'customer_data' => [
            'name' => 'Acme Inc',
            'email' => 'billing@acme.test',
        ],
        'total_minor' => 12_345,
        'currency' => 'MYR',
    ]);

    DocPayment::create([
        'doc_id' => $doc->id,
        'status' => DocPaymentStatus::Paid,
        'amount_minor' => 2_345,
        'currency' => $doc->currency,
        'payment_method' => 'cash',
        'reference' => 'PAY-1',
        'transaction_id' => null,
        'paid_at' => now(),
        'notes' => null,
    ]);

    $export = new Export;

    $columnMap = array_fill_keys([
        'doc_number',
        'doc_type',
        'status',
        'customer_name',
        'customer_email',
        'paid_minor',
    ], '');

    $exporter = new DocExporter($export, $columnMap, []);

    $doc = DocExporter::modifyQuery(Doc::query())->findOrFail($doc->getKey());
    $values = $exporter($doc);

    expect($values)->toHaveCount(count($columnMap));
    expect($values[0])->toBe($doc->doc_number);
    expect($values[1])->toBe('Invoice');
    expect($values[2])->toBe(DocStatus::labelFor(Paid::class, $doc));
    expect($values[3])->toBe('Acme Inc');
    expect($values[4])->toBe('billing@acme.test');
    expect($values[5])->toBe('23.45 MYR');
});

it('preloads paid_amount via modifyQuery to avoid N+1', function (): void {
    $doc = Doc::factory()->create([
        'currency' => 'MYR',
    ]);

    DocPayment::create([
        'doc_id' => $doc->id,
        'status' => DocPaymentStatus::Paid,
        'amount_minor' => 2_345,
        'currency' => $doc->currency,
        'payment_method' => 'cash',
        'reference' => 'PAY-1',
        'transaction_id' => null,
        'paid_at' => now(),
        'notes' => null,
    ]);

    $docWithAggregate = DocExporter::modifyQuery(Doc::query())
        ->whereKey($doc->id)
        ->firstOrFail();

    expect((int) $docWithAggregate->paid_minor)->toBe(2_345);
});

it('exports zero paid amount when no payments exist', function (): void {
    $doc = Doc::factory()->create([
        'currency' => 'MYR',
    ]);

    $docWithAggregate = DocExporter::modifyQuery(Doc::query())
        ->whereKey($doc->id)
        ->firstOrFail();

    $export = new Export;

    $columnMap = [
        'paid_minor' => '',
    ];

    $exporter = new DocExporter($export, $columnMap, []);

    $values = $exporter($docWithAggregate);

    expect($values[0])->toBe('0.00 MYR');
});

it('builds completed notification body for successful and failed rows', function (): void {
    $export = new Export;
    $export->successful_rows = 2;

    expect(DocExporter::getCompletedNotificationBody($export))->toContain('2 rows exported');

    $export->failed_rows = 3;
    $export->total_rows = 5;

    expect(DocExporter::getCompletedNotificationBody($export))->toContain('3 rows failed');
});

it('counts only settled payments in the document currency', function (): void {
    $doc = Doc::factory()->create(['currency' => 'MYR']);

    foreach ([
        [DocPaymentStatus::Paid, 'MYR', 2500],
        [DocPaymentStatus::Refunded, 'MYR', 1000],
        [DocPaymentStatus::Failed, 'MYR', 500],
        [DocPaymentStatus::Voided, 'MYR', 700],
        [DocPaymentStatus::Paid, 'JPY', 3000],
    ] as [$status, $currency, $amount]) {
        $doc->payments()->create([
            'status' => $status,
            'amount_minor' => $amount,
            'currency' => $currency,
            'payment_method' => 'cash',
            'paid_at' => now(),
        ]);
    }

    $result = DocExporter::modifyQuery(Doc::query())->findOrFail($doc->getKey());

    expect((int) $result->getAttribute('paid_minor'))->toBe(2500);
});
