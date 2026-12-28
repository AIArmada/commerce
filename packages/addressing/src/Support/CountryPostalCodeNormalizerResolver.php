<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Support;

use AIArmada\Addressing\Contracts\CountryGeographyProvider;
use AIArmada\Addressing\Contracts\CountryPostalCodeNormalizer;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

final class CountryPostalCodeNormalizerResolver
{
    /** @var array<string, class-string<CountryPostalCodeNormalizer>>|null */
    private ?array $normalizerClasses = null;

    /** @var array<array-key, mixed>|null */
    private ?array $configuredProviders = null;

    public function __construct(private readonly Container $container) {}

    /**
     * @return list<string>
     */
    public function lookupKeys(string $countryCode, string $code): array
    {
        $countryCode = mb_strtoupper(mb_trim($countryCode));
        $code = mb_strtoupper(mb_trim($code));
        $normalizerClass = $this->normalizerClasses()[$countryCode] ?? null;

        if ($normalizerClass === null) {
            return [$code];
        }

        $normalizer = $this->container->make($normalizerClass);

        if (! $normalizer instanceof CountryPostalCodeNormalizer) {
            return [$code];
        }

        return $normalizer->postalCodeLookupKeys($code);
    }

    /** @return array<string, class-string<CountryPostalCodeNormalizer>> */
    private function normalizerClasses(): array
    {
        $configured = config('addressing.geography.providers', []);

        if (! is_array($configured)) {
            throw new InvalidArgumentException('Addressing geography providers must be class strings.');
        }

        if ($this->normalizerClasses !== null && $this->configuredProviders === $configured) {
            return $this->normalizerClasses;
        }

        /** @var array<string, class-string<CountryPostalCodeNormalizer>> $map */
        $map = [];

        foreach ($configured as $providerClass) {
            if (! is_string($providerClass)) {
                throw new InvalidArgumentException('Addressing geography providers must be class strings.');
            }

            $provider = $this->container->make($providerClass);

            if (! $provider instanceof CountryGeographyProvider
                || ! $provider instanceof CountryPostalCodeNormalizer) {
                continue;
            }

            $map[mb_strtoupper(mb_trim($provider->countryCode()))] ??= $provider::class;
        }

        $this->configuredProviders = $configured;
        $this->normalizerClasses = $map;

        return $map;
    }
}
