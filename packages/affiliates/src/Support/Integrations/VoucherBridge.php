<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Support\Integrations;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;

final class VoucherBridge
{
    private bool $available;

    public function __construct()
    {
        $this->available = interface_exists('AIArmada\\Vouchers\\Features\\Lifecycle\\Api\\LifecycleApi') && class_exists('AIArmada\\FilamentVouchers\\Resources\\VoucherResource');
    }

    public function warm(): void {}

    public function isAvailable(): bool
    {
        return $this->available && (bool) config('filament-affiliates.integrations.filament_vouchers', true);
    }

    public function resolveUrl(?string $code): ?string
    {
        if (! $this->isAvailable() || ! $code) {
            return null;
        }

        $voucherResourceClass = 'AIArmada\\FilamentVouchers\\Resources\\VoucherResource';

        $voucherQuery = $voucherResourceClass::getEloquentQuery()->where('code', $code);

        if (OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
            $voucherQuery = OwnerUiScope::apply($voucherQuery, includeGlobal: false);
        }

        $voucher = $voucherQuery->first();

        if (! $voucher) {
            return null;
        }

        return $voucherResourceClass::getUrl('view', ['record' => $voucher]);
    }
}
