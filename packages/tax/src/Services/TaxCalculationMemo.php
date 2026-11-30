<?php

declare(strict_types=1);

namespace AIArmada\Tax\Services;

use AIArmada\Addressing\Data\ResolvedAddressGeographyData;
use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Collection;

final class TaxCalculationMemo
{
    private const int MAX_ENTRIES = 500;

    private ?CarbonImmutable $effectiveAt = null;

    /**
     * @var array<string, Collection<int, TaxRate>>
     */
    private array $rates = [];

    /**
     * @var array<string, TaxExemption|null>
     */
    private array $exemptions = [];

    /** @var array<string, list<TaxZone>> */
    private array $jurisdictions = [];

    /** @var array<string, ResolvedAddressGeographyData> */
    private array $geographies = [];

    public function effectiveAt(): CarbonImmutable
    {
        return $this->effectiveAt ??= CarbonImmutable::now('UTC');
    }

    /**
     * @param  Closure(): Collection<int, TaxRate>  $resolver
     * @return Collection<int, TaxRate>
     */
    public function rates(string $key, Closure $resolver): Collection
    {
        if (array_key_exists($key, $this->rates)) {
            return $this->rates[$key];
        }

        if (count($this->rates) >= self::MAX_ENTRIES) {
            $this->rates = [];
        }

        return $this->rates[$key] = $resolver();
    }

    /**
     * @param  Closure(): (TaxExemption|null)  $resolver
     */
    public function exemption(string $key, Closure $resolver): ?TaxExemption
    {
        if (array_key_exists($key, $this->exemptions)) {
            return $this->exemptions[$key];
        }

        if (count($this->exemptions) >= self::MAX_ENTRIES) {
            $this->exemptions = [];
        }

        return $this->exemptions[$key] = $resolver();
    }

    /**
     * @param  Closure(): list<TaxZone>  $resolver
     * @return list<TaxZone>
     */
    public function jurisdictions(string $key, Closure $resolver): array
    {
        if (array_key_exists($key, $this->jurisdictions)) {
            return $this->jurisdictions[$key];
        }

        if (count($this->jurisdictions) >= self::MAX_ENTRIES) {
            $this->jurisdictions = [];
        $this->geographies = [];
        }

        return $this->jurisdictions[$key] = $resolver();
    }

    /** @param Closure(): ResolvedAddressGeographyData $resolver */
    public function geography(string $key, Closure $resolver): ResolvedAddressGeographyData
    {
        if (isset($this->geographies[$key])) {
            return $this->geographies[$key];
        }

        if (count($this->geographies) >= self::MAX_ENTRIES) {
            $this->geographies = [];
        }

        return $this->geographies[$key] = $resolver();
    }

    public function flush(): void
    {
        $this->rates = [];
        $this->exemptions = [];
        $this->jurisdictions = [];
        $this->effectiveAt = null;
    }
}
