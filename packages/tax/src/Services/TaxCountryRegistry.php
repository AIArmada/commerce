<?php

declare(strict_types=1);

namespace AIArmada\Tax\Services;

use AIArmada\Addressing\Features\Geography\Api\GeographyAdminApi;
use AIArmada\Tax\Contracts\CountryTaxSystemInterface;
use AIArmada\Tax\Countries\DataCountryTaxSystem;
use AIArmada\Tax\Countries\Systems\EuCountryTaxSystem;
use AIArmada\Tax\Countries\Systems\GenericCountryTaxSystem;
use InvalidArgumentException;

final class TaxCountryRegistry
{
    /** @var array<string, CountryTaxSystemInterface> */
    private array $systems = [];

    /** @var array<string, array{coverage: string, reviewed_on: string, sources: list<string>}>|null */
    private ?array $bundledReviews = null;

    /** @var array<string, array{name: string, type: string, currency: string, tax_id_label: string, prices_include_tax: bool, shipping_taxable: bool, tax_id_pattern?: string, rates: array<string, int>, regions?: array<string, array{name: string, state_code: string, rates: array<string, int>}>, rate_windows?: array<string, list<array{rate: int, effective_from?: string, effective_until?: string}>>, rate_changes?: array<string, array{previous_rate: int, effective_from: string}>, temporary_rates?: array<string, array{rate: int, effective_from: ?string, effective_until: string}>, eu?: bool}> */
    private array $definitions;

    public function __construct(private readonly GenericCountryTaxSystem $fallback)
    {
        $this->definitions = require __DIR__ . '/../../resources/countries.php';

        foreach (self::configuredClasses() as $class) {
            $system = app($class);
            $code = $system->countryCode();

            if (preg_match('/^[A-Z]{2}$/D', $code) !== 1) {
                throw new InvalidArgumentException('Configured tax country system must return an uppercase ISO2 country code.');
            }

            $this->systems[$code] = $system;
        }
    }

    /** @return list<class-string<CountryTaxSystemInterface>> */
    public static function configuredClasses(): array
    {
        $configured = config('tax.countries.systems', []);

        if (! is_array($configured)) {
            throw new InvalidArgumentException('Configured tax country systems must be an array of class strings.');
        }

        $classes = [];

        foreach ($configured as $class) {
            if (! is_string($class) || ! is_a($class, CountryTaxSystemInterface::class, true)) {
                throw new InvalidArgumentException('Configured tax country systems must implement CountryTaxSystemInterface.');
            }

            $classes[] = $class;
        }

        return $classes;
    }

    public function forCountry(?string $countryCode): CountryTaxSystemInterface
    {
        $code = mb_strtoupper(mb_trim($countryCode ?? ''));

        if (isset($this->systems[$code])) {
            return $this->systems[$code];
        }

        $definition = $this->definitions[$code] ?? null;

        if ($definition === null) {
            return $this->fallback;
        }

        return $this->systems[$code] = ($definition['eu'] ?? false)
            ? new EuCountryTaxSystem($code, $definition)
            : new DataCountryTaxSystem($code, $definition);
    }

    public function has(string $countryCode): bool
    {
        $code = mb_strtoupper(mb_trim($countryCode));

        return isset($this->systems[$code]) || isset($this->definitions[$code]);
    }

    /** @return array<string, CountryTaxSystemInterface> */
    public function all(): array
    {
        $systems = [];

        foreach ($this->availableCodes() as $code) {
            $systems[$code] = $this->forCountry($code);
        }

        return $systems;
    }

    /**
     * Describes the shipped baseline, not an application's configured override.
     *
     * @return array{coverage: string, reviewed_on: string, sources: list<string>}|null
     */
    public function bundledReview(string $countryCode): ?array
    {
        $this->bundledReviews ??= require __DIR__ . '/../../resources/country-reviews.php';

        return $this->bundledReviews[mb_strtoupper(mb_trim($countryCode))] ?? null;
    }

    /**
     * Report coverage for the canonical seeded Addressing catalog, without treating
     * an unreviewed jurisdiction as a zero-tax preset.
     *
     * @return list<array{code: string, name: string, coverage: string, reviewed_on: ?string}>
     */
    public function geographicCoverage(): array
    {
        $rows = [];
        $countries = app(GeographyAdminApi::class)->countryCodeOptions();
        ksort($countries);

        foreach ($countries as $code => $name) {
            $review = $this->bundledReview($code);
            $rows[] = [
                'code' => $code,
                'name' => $name,
                'coverage' => $review['coverage'] ?? ($this->has($code) ? 'custom-system' : 'unreviewed'),
                'reviewed_on' => $review['reviewed_on'] ?? null,
            ];
        }

        return $rows;
    }

    /** @return list<string> */
    public function availableCodes(): array
    {
        $codes = array_values(array_unique([...array_keys($this->definitions), ...array_keys($this->systems)]));
        sort($codes);

        return $codes;
    }
}
