<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashierChip\Concerns;

use Illuminate\Support\Str;

trait HasSetupPaymentMethodIdempotencyKey
{
    public ?string $setupPaymentMethodIdempotencyKey = null;

    /**
     * Add the current setup-attempt key to billable options.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    protected function setupPaymentMethodOptions(array $options = []): array
    {
        $options['idempotency_key'] = $this->getSetupPaymentMethodIdempotencyKey();

        return $options;
    }

    protected function getSetupPaymentMethodIdempotencyKey(): string
    {
        return $this->setupPaymentMethodIdempotencyKey ??= (string) Str::uuid();
    }

    protected function resetSetupPaymentMethodIdempotencyKey(): void
    {
        $this->setupPaymentMethodIdempotencyKey = null;
    }
}
