<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Support\Integrations;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;

final class VoucherBridge
{
    private bool $available;

    /** @var array<string, mixed> */
    private array $cache = [];

    public function __construct()
    {
        $this->available = \class_exists('AIArmada\\Vouchers\\Features\\Lifecycle\\Models\\Voucher') && \class_exists('AIArmada\\FilamentVouchers\\Resources\\VoucherResource');
    }

    public function warm(): void
    {
        $this->cache = [];
    }

    public function isAvailable(): bool
    {
        return $this->available && (bool) config('filament-affiliates.integrations.filament_vouchers', true);
    }

    public function resolveUrl(?string $code): ?string
    {
        if (! $this->isAvailable() || ! $code) {
            return null;
        }

        $ownerKey = OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled
            ? OwnerScopeKey::forOwner(OwnerContext::resolve())
            : 'unscoped';
        $cacheKey = $code . '|' . $ownerKey;

        $value = $this->cached($cacheKey, function () use ($code): ?string {
            $voucherResourceClass = 'AIArmada\\FilamentVouchers\\Resources\\VoucherResource';
            $voucherQuery = $voucherResourceClass::getEloquentQuery()->where('code', $code);

            if (OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
                $owner = OwnerContext::resolve();
                $voucherQuery->forOwner($owner, false);
            }

            $voucher = $voucherQuery->first();

            if (! $voucher) {
                return null;
            }

            return $voucherResourceClass::getUrl('view', ['record' => $voucher]);
        });

        return is_string($value) ? $value : null;
    }

    private function cached(string $key, callable $resolver): mixed
    {
        if (app()->bound('request')) {
            $attributeKey = 'affiliates.integrations.voucher_bridge.urls';
            $cache = request()->attributes->get($attributeKey);
            $cache = is_array($cache) ? $cache : [];

            if (array_key_exists($key, $cache)) {
                return $cache[$key];
            }

            $value = $resolver();

            if ($value !== null) {
                $cache[$key] = $value;
                request()->attributes->set($attributeKey, $cache);
            }

            return $value;
        }

        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        $value = $resolver();

        if ($value !== null) {
            $this->cache[$key] = $value;
        }

        return $value;
    }
}
