<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Concerns;

use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Exceptions\CustomerAlreadyCreated;
use AIArmada\CashierChip\Exceptions\InvalidCustomer;
use AIArmada\Chip\Data\ClientData;
use AIArmada\Chip\Features\Collect\Models\ChipCustomerLink;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentCustomerData;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use Illuminate\Database\Eloquent\Relations\MorphOne;

trait ManagesCustomer
{
    public function chipId(): ?string
    {
        return $this->exists ? Cashier::chipCustomerDirectory()->getChipCustomerId($this->chipSubjectReference()) : null;
    }

    /**
     * @return MorphOne<ChipCustomerLink, $this>
     */
    public function chipCustomerLink(): MorphOne
    {
        return $this->morphOne(ChipCustomerLink::class, 'subject');
    }

    public function getChipIdAttribute(): ?string
    {
        return $this->chipId();
    }

    public function hasChipId(): bool
    {
        return $this->chipId() !== null;
    }

    /**
     * Create a CHIP customer for the given model.
     *
     * @param  array<string, mixed>  $options
     *
     * @throws CustomerAlreadyCreated
     */
    public function createAsChipCustomer(array $options = []): ClientData
    {
        if ($this->hasChipId()) {
            throw CustomerAlreadyCreated::exists($this);
        }

        Cashier::chipCustomerDirectory()->assertCanCreate($this->chipSubjectReference());

        $payload = array_merge([
            'email' => $this->chipEmail(),
            'full_name' => $this->chipName(),
            'phone' => $this->chipPhone(),
            'country' => $this->chipCountry(),
        ], $options);

        // Add address if available
        if ($address = $this->chipAddress()) {
            $payload = array_merge($payload, $address);
        }

        $client = Cashier::chip()->createClient(array_filter($payload));

        Cashier::chipCustomerDirectory()->link(
            $this->chipSubjectReference(),
            $client->id,
            $this->toPaymentCustomerData()->getCustomerMetadata(),
        );

        return $client;
    }

    /**
     * Update the underlying CHIP customer information for the model.
     *
     * @param  array<string, mixed>  $options
     */
    public function updateChipCustomer(array $options = []): ClientData
    {
        $clientId = $this->chipId() ?? throw InvalidCustomer::notYetCreated($this);

        return Cashier::chip()->updateClient($clientId, array_filter(array_merge([
            'full_name' => $this->chipName(),
            'email' => $this->chipEmail(),
            'phone' => $this->chipPhone(),
            'country' => $this->chipCountry(),
            ...$this->chipAddress(),
        ], $options)));
    }

    /**
     * Get the CHIP customer instance for the current user or create one.
     *
     * @param  array<string, mixed>  $options
     */
    public function createOrGetChipCustomer(array $options = []): ClientData
    {
        if ($this->hasChipId()) {
            return $this->asChipCustomer();
        }

        return $this->createAsChipCustomer($options);
    }

    /**
     * Update the CHIP customer information for the current user or create one.
     *
     * @param  array<string, mixed>  $options
     */
    public function updateOrCreateChipCustomer(array $options = []): ClientData
    {
        if ($this->hasChipId()) {
            return $this->updateChipCustomer($options);
        }

        return $this->createAsChipCustomer($options);
    }

    /**
     * Sync the customer's information to CHIP for the current user or create one.
     *
     * @param  array<string, mixed>  $options
     */
    public function syncOrCreateChipCustomer(array $options = []): ClientData
    {
        if ($this->hasChipId()) {
            return $this->syncChipCustomerDetails();
        }

        return $this->createAsChipCustomer($options);
    }

    public function asChipCustomer(): ClientData
    {
        $clientId = $this->chipId() ?? throw InvalidCustomer::notYetCreated($this);

        return Cashier::chip()->getClient($clientId);
    }

    public function chipName(): ?string
    {
        return $this->name ?? null;
    }

    public function chipEmail(): ?string
    {
        return $this->email ?? null;
    }

    public function chipPhone(): ?string
    {
        return $this->phone ?? null;
    }

    public function chipCountry(): ?string
    {
        return $this->country ?? 'MY';
    }

    /**
     * Get the address that should be synced to CHIP.
     *
     * @return array<string, string>
     */
    public function chipAddress(): array
    {
        return [];

        // return [
        //     'street_address' => '1 Main St.',
        //     'city' => 'Kuala Lumpur',
        //     'zip_code' => '50000',
        //     'state' => 'Wilayah Persekutuan',
        //     'country' => 'MY',
        // ];
    }

    public function syncChipCustomerDetails(): ClientData
    {
        return $this->updateChipCustomer(array_filter([
            'full_name' => $this->chipName(),
            'email' => $this->chipEmail(),
            'phone' => $this->chipPhone(),
            'country' => $this->chipCountry(),
            ...$this->chipAddress(),
        ]));
    }

    public function preferredCurrency(): string
    {
        return config('cashier-chip.currency', 'MYR');
    }

    /**
     * Get the customer's balance as a formatted string.
     *
     * Note: CHIP doesn't natively support customer balances like Stripe.
     * This returns a formatted zero balance for API compatibility.
     */
    public function balance(): string
    {
        return $this->formatAmount($this->rawBalance());
    }

    /**
     * Get the customer's raw balance in the smallest currency unit.
     *
     * Note: CHIP doesn't natively support customer balances like Stripe.
     * This returns 0 for API compatibility.
     */
    public function rawBalance(): int
    {
        return 0;
    }

    public function hasBalance(): bool
    {
        return $this->rawBalance() > 0;
    }

    public function hasNegativeBalance(): bool
    {
        return $this->rawBalance() < 0;
    }

    /**
     * Determine if the customer is not invoiceable.
     */
    public function isNotTaxExempt(): bool
    {
        return true;
    }

    public function isTaxExempt(): bool
    {
        return false;
    }

    public function reverseChargeApplies(): bool
    {
        return false;
    }

    /**
     * Determine if the customer has a CHIP customer ID and throw an exception if not.
     *
     * @throws InvalidCustomer
     */
    protected function assertCustomerExists(): void
    {
        if (! $this->hasChipId()) {
            throw InvalidCustomer::notYetCreated($this);
        }
    }

    private function chipSubjectReference(): RecordReference
    {
        return new RecordReference($this->getMorphClass(), (string) $this->getKey());
    }

    private function toPaymentCustomerData(): PaymentCustomerData
    {
        $address = $this->chipAddress();

        return new PaymentCustomerData(
            email: $this->chipEmail() ?? '',
            name: $this->chipName(),
            phone: $this->chipPhone(),
            country: $this->chipCountry(),
            billingStreetAddress: $address['street_address'] ?? $address['line1'] ?? null,
            billingCity: $address['city'] ?? null,
            billingState: $address['state'] ?? null,
            billingPostalCode: $address['zip_code'] ?? $address['postcode'] ?? null,
            billingCountry: $address['country'] ?? $this->chipCountry(),
            metadata: [
                'billable_type' => $this->getMorphClass(),
                'billable_id' => (string) $this->getKey(),
            ],
        );
    }

    protected function formatAmount(int $amount): string
    {
        return MoneyFormatter::formatMinor($amount, $this->preferredCurrency());
    }
}
