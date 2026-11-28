<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Cashier\Fixtures;

use AIArmada\Cashier\Concerns\Billable;
use AIArmada\Cashier\Contracts\BillableContract;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * Test fixture for a billable user.
 *
 * This is a minimal implementation for testing. In real applications,
 * this would use the gateway-specific traits (StripeBillable, ChipBillable)
 * alongside the unified Billable trait.
 */
class User extends Authenticatable implements BillableContract
{
    use Billable;

    protected $guarded = [];

    protected $casts = [
        'trial_ends_at' => 'datetime',
    ];

    /**
     * Get the customer name.
     */
    public function customerName(): ?string
    {
        return $this->name;
    }

    /**
     * Get the customer email.
     */
    public function customerEmail(): ?string
    {
        return $this->email;
    }

    /**
     * Get the customer phone.
     */
    public function customerPhone(): ?string
    {
        return $this->phone ?? null;
    }

    public function customerAddress(): array
    {
        return [];
    }

    public function preferredCurrency(): string
    {
        return (string) config('cashier.currency', 'USD');
    }

    public function preferredLocale(): ?string
    {
        $locale = config('cashier.locale');

        return is_string($locale) ? $locale : null;
    }

    public function chipId(): ?string
    {
        return $this->chip_id;
    }

    public function hasChipId(): bool
    {
        return $this->chipId() !== null;
    }
}
