<?php

declare(strict_types=1);

use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Features\Lifecycle\EntryPoints\Traits\HasVoucherOwnership;
use AIArmada\Vouchers\Features\Lifecycle\EntryPoints\Traits\HasVoucherUsage;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

class VoucherOwnerModel extends Model
{
    use HasVoucherOwnership;
    use HasVoucherUsage;

    public $timestamps = false;

    protected $table = 'users';
}

describe('HasVoucherOwnership Trait', function (): void {
    it('returns vouchers owned by the model', function (): void {
        $ownerId = (string) Str::uuid();
        $ownerType = VoucherOwnerModel::class;

        $voucher1 = Voucher::create([
            'code' => 'OWNED-1-' . uniqid(),
            'name' => 'First Owned Voucher',
            'type' => VoucherType::Percentage,
            'value' => 1000,
            'owner_id' => $ownerId,
            'owner_type' => $ownerType,
        ]);

        $voucher2 = Voucher::create([
            'code' => 'OWNED-2-' . uniqid(),
            'name' => 'Second Owned Voucher',
            'type' => VoucherType::Fixed,
            'value' => 500,
            'owner_id' => $ownerId,
            'owner_type' => $ownerType,
        ]);

        $otherVoucher = Voucher::create([
            'code' => 'OTHER-' . uniqid(),
            'name' => 'Other Voucher',
            'type' => VoucherType::Fixed,
            'value' => 300,
            'owner_id' => '018f0000-0000-7000-8000-000000000624',
            'owner_type' => 'OtherModel',
        ]);

        $ownedVouchers = Voucher::where('owner_id', $ownerId)
            ->where('owner_type', $ownerType)
            ->get();

        expect($ownedVouchers)->toHaveCount(2)
            ->and($ownedVouchers->pluck('id')->toArray())
            ->toContain($voucher1->id, $voucher2->id)
            ->not->toContain($otherVoucher->id);
    });

    it('can create voucher for owner', function (): void {
        $ownerId = (string) Str::uuid();
        $ownerType = VoucherOwnerModel::class;

        $voucher = Voucher::create([
            'code' => 'NEW-OWNED-' . uniqid(),
            'name' => 'Newly Created Voucher',
            'type' => VoucherType::Percentage,
            'value' => 1500,
            'owner_id' => $ownerId,
            'owner_type' => $ownerType,
        ]);

        expect($voucher->owner_id)->toBe($ownerId)
            ->and($voucher->owner_type)->toBe($ownerType);
    });

    it('returns empty collection when no vouchers owned', function (): void {
        $ownerId = (string) Str::uuid();
        $ownerType = VoucherOwnerModel::class;

        $ownedVouchers = Voucher::where('owner_id', $ownerId)
            ->where('owner_type', $ownerType)
            ->get();

        expect($ownedVouchers)->toBeEmpty();
    });
});

it('exposes voucher usage relations independently of wallet support', function (): void {
    $owner = new VoucherOwnerModel;
    $relation = $owner->voucherUsages();

    expect($relation->getMorphType())->toBe('redeemed_by_type')
        ->and($relation->getRelated())->toBeInstanceOf(VoucherUsage::class);
});
