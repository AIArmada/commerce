<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\Docs\Features\Payments\Models\DocPayment;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\States\Paid;
use AIArmada\Docs\States\PartiallyPaid;
use AIArmada\Docs\States\Sent;
use AIArmada\FilamentDocs\Actions\RecordPaymentAction;

uses(FilamentTestCase::class);

it('records a payment and updates document status', function (): void {
    $doc = Doc::factory()->create([
        'status' => Sent::class,
        'total_minor' => 100,
        'currency' => 'MYR',
    ]);

    $method = new ReflectionMethod(RecordPaymentAction::class, 'recordPayment');

    $method->invoke(null, $doc, [
        'amount_minor' => 25,
        'payment_method' => 'cash',
        'reference' => 'PAY-001',
        'paid_at' => now(),
        'notes' => 'partial',
    ]);

    $doc->refresh();

    expect($doc->status->equals(PartiallyPaid::class))->toBeTrue();
    expect(DocPayment::query()->where('doc_id', $doc->id)->count())->toBe(1);

    $method->invoke(null, $doc, [
        'amount_minor' => 75,
        'payment_method' => 'cash',
        'reference' => 'PAY-002',
        'paid_at' => now(),
        'notes' => null,
    ]);

    $doc->refresh();

    expect($doc->status->equals(Paid::class))->toBeTrue();
    expect($doc->paid_at)->not()->toBeNull();
    expect(DocPayment::query()->where('doc_id', $doc->id)->count())->toBe(2);
});
