<?php

declare(strict_types=1);

use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('stores the canonical active status for database-level default inserts', function (): void {
    $id = Str::uuid()->toString();

    DB::table((new Voucher)->getTable())->insert([
        'id' => $id,
        'code' => 'DB-DEFAULT',
        'name' => 'Database Default',
        'type' => 'fixed',
        'value' => 100,
        'currency' => 'USD',
    ]);

    expect(DB::table((new Voucher)->getTable())->where('id', $id)->value('status'))->toBe('active');
});

it('rejects duplicate global voucher codes through the portable unique key', function (): void {
    Voucher::query()->create([
        'code' => 'GLOBAL-UNIQUE',
        'name' => 'First Global',
        'type' => 'fixed',
        'value' => 100,
        'currency' => 'USD',
        'status' => 'active',
    ]);

    expect(fn () => Voucher::query()->create([
        'code' => 'GLOBAL-UNIQUE',
        'name' => 'Second Global',
        'type' => 'fixed',
        'value' => 100,
        'currency' => 'USD',
        'status' => 'active',
    ]))->toThrow(QueryException::class);
});
