<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\FilamentVouchers\Actions\BulkGenerateVouchersAction;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use Illuminate\Validation\ValidationException;

uses(FilamentTestCase::class);

function bulkGenerate(array $data): void
{
    $action = BulkGenerateVouchersAction::make();
    $action->evaluate($action->getActionFunction(), ['data' => $data]);
}

function bulkPayload(array $overrides = []): array
{
    return array_merge([
        'count' => 3,
        'name' => 'Bulk',
        'type' => 'fixed',
        'value' => '5.00',
        'currency' => 'MYR',
        'prefix' => 'TST',
        'usage_limit' => null,
    ], $overrides);
}

it('creates the requested batch with unique codes', function (): void {
    bulkGenerate(bulkPayload());

    $codes = Voucher::query()->where('name', 'like', 'Bulk #%')->pluck('code');

    expect($codes)->toHaveCount(3)
        ->and($codes->unique())->toHaveCount(3)
        ->and($codes->first())->toStartWith('TST-');
});

it('tolerates a missing prefix without crashing', function (): void {
    $payload = bulkPayload(['count' => 1, 'name' => 'NoPrefix']);
    unset($payload['prefix']);

    bulkGenerate($payload);

    expect(Voucher::query()->where('name', 'like', 'NoPrefix #%')->count())->toBe(1);
});

it('rejects forged counts, invalid voucher types and invalid usage limits before creating records', function (array $overrides): void {
    expect(fn () => bulkGenerate(bulkPayload(['name' => 'Invalid Batch', ...$overrides])))
        ->toThrow(ValidationException::class);

    expect(Voucher::query()->where('name', 'like', 'Invalid Batch #%')->exists())->toBeFalse();
})->with([
    'oversized count' => [['count' => 5000]],
    'fractional count' => [['count' => '1.5']],
    'fractional usage limit' => [['usage_limit' => '2.5']],
    'zero usage limit' => [['usage_limit' => 0]],
    'unknown type' => [['type' => 'not-a-voucher-type']],
]);
