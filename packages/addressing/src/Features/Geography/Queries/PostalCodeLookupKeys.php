<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\Geography\Queries;

use AIArmada\Addressing\Contracts\CountryGeographyProvider;
use AIArmada\Addressing\Contracts\CountryPostalCodeNormalizer;
use Illuminate\Contracts\Container\Container;

final class PostalCodeLookupKeys
{
    /** @var array<string, ?class-string<CountryPostalCodeNormalizer>> */
    private array $postalCodeNormalizers = [];

    /** @var array<array-key, mixed>|null */
    private ?array $configuredProviders = null;

    public function __construct(private readonly Container $container) {}

    /** @return list<string> */
    public function resolve(string $postalCode, ?string $countryCode): array
    {
        $postalCode = mb_trim($postalCode);

        if ($countryCode === null) {
            return [$postalCode];
        }

        $countryCode = mb_strtoupper(mb_trim($countryCode));
        $configured = config('addressing.geography.providers', []);

        if ($this->configuredProviders !== $configured) {
            $this->configuredProviders = is_array($configured) ? $configured : [];
            $this->postalCodeNormalizers = [];
        }

        if (! array_key_exists($countryCode, $this->postalCodeNormalizers)) {
            $this->postalCodeNormalizers[$countryCode] = $this->resolvePostalCodeNormalizer($countryCode);
        }

        $normalizer = $this->postalCodeNormalizers[$countryCode];

        if ($normalizer === null) {
            return [$postalCode];
        }

        return $this->container->make($normalizer)->postalCodeLookupKeys($postalCode);
    }

    /** @return ?class-string<CountryPostalCodeNormalizer> */
    private function resolvePostalCodeNormalizer(string $countryCode): ?string
    {
        foreach (config('addressing.geography.providers', []) as $providerClass) {
            if (! is_string($providerClass)) {
                continue;
            }

            $provider = $this->container->make($providerClass);

            if (! $provider instanceof CountryGeographyProvider
                || mb_strtoupper(mb_trim($provider->countryCode())) !== $countryCode) {
                continue;
            }

            return $provider instanceof CountryPostalCodeNormalizer ? $provider::class : null;
        }

        return null;
    }
}
