<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Support\ExtractionRaceDatabase;
use AIArmada\Docs\Contracts\DocumentSequenceSettings;
use AIArmada\Docs\Data\DocType;
use AIArmada\Docs\Features\Numbering\Actions\SequenceManager;
use AIArmada\Docs\Features\Numbering\Models\DocSequence;
use AIArmada\Docs\Features\Numbering\Models\SequenceNumber;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    SequenceNumber::query()->delete();
    DocSequence::query()->delete();
});

test('it creates default sequence when none exists', function (): void {
    $manager = app(SequenceManager::class);

    $sequence = $manager->createDefaultSequence('invoice');

    expect($sequence)
        ->toBeInstanceOf(DocSequence::class)
        ->and($sequence->doc_type)->toBe(DocType::Invoice)
        ->and($sequence->is_active)->toBeTrue();

    $found = $manager->getActiveSequence('invoice');

    expect($found)->not->toBeNull()
        ->and($found->id)->toBe($sequence->id);
});

test('it generates document numbers for invoice type', function (): void {
    $manager = app(SequenceManager::class);

    $number1 = $manager->generate('invoice');
    $number2 = $manager->generate('invoice');

    expect($number1)->toBeString()
        ->and($number2)->toBeString()
        ->and($number1)->not->toBe($number2)
        ->and($number1)->toStartWith('INV');

    $numericParts = array_filter(explode('-', $number1), 'is_numeric');
    $numericPart = array_pop($numericParts);

    expect($numericPart)->toBe('000001');
});

test('it generates document numbers using DocType enum', function (): void {
    $manager = app(SequenceManager::class);

    $number = $manager->generate(DocType::Invoice);

    expect($number)->toBeString();
});

test('it returns null when no active sequence exists', function (): void {
    $manager = app(SequenceManager::class);

    $found = $manager->getActiveSequence('nonexistent');

    expect($found)->toBeNull();
});

test('it previews next number without generating', function (): void {
    $manager = app(SequenceManager::class);

    $preview = $manager->preview('invoice');
    $preview2 = $manager->preview('invoice');

    expect($preview)->toBe($preview2);
});

test('it reserves specific numbers', function (): void {
    $manager = app(SequenceManager::class);

    $result = $manager->reserve('invoice', 100);

    expect($result)->toBeTrue();

    $next = $manager->generate('invoice');
    expect($next)->toContain('101');
});

test('it parses document numbers correctly', function (): void {
    $manager = app(SequenceManager::class);

    $parsed = $manager->parse('INV-2412-000001');

    expect($parsed['prefix'])->toBe('INV')
        ->and($parsed['period'])->toBe('2412')
        ->and($parsed['number'])->toBe(1);
});

test('it parses simple document numbers', function (): void {
    $manager = app(SequenceManager::class);

    $parsed = $manager->parse('INV-000001');

    expect($parsed['prefix'])->toBe('INV')
        ->and($parsed['number'])->toBe(1);
});

test('sequence numbers increment correctly', function (): void {
    $manager = app(SequenceManager::class);

    $numbers = [];
    for ($i = 0; $i < 5; $i++) {
        $numbers[] = $manager->generate('invoice');
    }

    $numericParts = array_map(function ($n) {
        $parsed = app(SequenceManager::class)->parse($n);

        return $parsed['number'];
    }, $numbers);

    expect($numericParts)->toBe([1, 2, 3, 4, 5]);
});

test('different doc types have independent sequences', function (): void {
    $manager = app(SequenceManager::class);

    $invoiceNum1 = $manager->generate('invoice');
    $receiptNum1 = $manager->generate('receipt');
    $invoiceNum2 = $manager->generate('invoice');
    $receiptNum2 = $manager->generate('receipt');

    $invoiceParsed = $manager->parse($invoiceNum2);
    $receiptParsed = $manager->parse($receiptNum2);

    expect($invoiceParsed['number'])->toBe(2)
        ->and($receiptParsed['number'])->toBe(2);
});

test('rejects nonpositive reserved numbers', function (): void {
    expect(fn () => app(SequenceManager::class)->reserve('invoice', 0))
        ->toThrow(InvalidArgumentException::class);
});

test('sequence settings preserve issued numbering and reject duplicate active sequences', function (): void {
    $settings = app(DocumentSequenceSettings::class);
    $data = [
        'name' => 'Invoice Sequence',
        'doc_type' => 'invoice',
        'prefix' => 'INV',
        'format' => '{PREFIX}-{YYMM}-{NUMBER}',
        'reset_frequency' => 'yearly',
        'start_number' => 1,
        'increment' => 1,
        'padding' => 6,
        'is_active' => true,
    ];

    $id = $settings->create($data);
    expect(fn () => $settings->create(array_merge($data, ['name' => 'Another'])))
        ->toThrow(ValidationException::class);

    app(SequenceManager::class)->generate('invoice');

    expect(fn () => $settings->update($id, ['start_number' => 100]))
        ->toThrow(ValidationException::class);
    expect(fn () => $settings->update($id, ['is_active' => false]))
        ->toThrow(ValidationException::class);
    expect(fn () => $settings->remove([$id]))
        ->toThrow(ValidationException::class);

    $settings->update($id, ['name' => 'Renamed']);
    expect(DocSequence::query()->findOrFail($id)->name)->toBe('Renamed');
    expect(app(SequenceManager::class)->generate('invoice'))->toEndWith('000002');
});

test('preview formats the first number without persisting a sequence', function (): void {
    config([
        'docs.types.invoice.numbering.prefix' => 'BILL',
        'docs.numbering.format.default' => '{PREFIX}/{YYYY}/{NUMBER}',
        'docs.numbering.format.suffix_length' => 4,
    ]);
    $manager = app(SequenceManager::class);
    $preview = $manager->preview('invoice');

    expect($preview)->toBe('BILL/' . now()->format('Y') . '/0001')
        ->and(DocSequence::query()->exists())->toBeFalse()
        ->and($manager->generate('invoice'))->toBe($preview);
});

test('the sequence row serializes generation and reservation before the first period counter exists', function (): void {
    ExtractionRaceDatabase::run('docs', function (ExtractionRaceDatabase $race): void {
        $manager = app(SequenceManager::class);
        $manager->createDefaultSequence('invoice');
        $lock = fn () => $manager->getActiveSequence('invoice');
        $race->blocked($lock, fn () => $manager->generate('invoice'));
        $race->blocked($lock, fn () => $manager->reserve('invoice', 7));
        $manager->reserve('invoice', 7);
        expect($manager->generate('invoice'))->toEndWith('000008');
    });
});
