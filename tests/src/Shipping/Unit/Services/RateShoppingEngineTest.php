<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Shipping\Contracts\RateSelectionStrategyInterface;
use AIArmada\Shipping\Contracts\ShippingDriverInterface;
use AIArmada\Shipping\Data\AddressData;
use AIArmada\Shipping\Data\PackageData;
use AIArmada\Shipping\Data\RateQuoteData;
use AIArmada\Shipping\Features\Rates\Persistence\RateCache;
use AIArmada\Shipping\Features\Rates\Queries\RateShoppingEngine;
use AIArmada\Shipping\ShippingManager;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Concurrency;

describe('RateShoppingEngine', function (): void {
    beforeEach(function (): void {
        config(['shipping.owner.enabled' => false]);
    });

    it('can get all rates from multiple carriers', function (): void {
        $shippingManager = Mockery::mock(ShippingManager::class);

        $fedexDriver = Mockery::mock(ShippingDriverInterface::class);
        $upsDriver = Mockery::mock(ShippingDriverInterface::class);

        $fedexDriver->shouldReceive('getCarrierCode')->andReturn('fedex');
        $upsDriver->shouldReceive('getCarrierCode')->andReturn('ups');

        $fedexDriver->shouldReceive('servicesDestination')->andReturn(true);
        $upsDriver->shouldReceive('servicesDestination')->andReturn(true);

        $shippingManager->shouldReceive('hasDriver')->with('fedex')->andReturn(true);
        $shippingManager->shouldReceive('hasDriver')->with('ups')->andReturn(true);
        $shippingManager->shouldReceive('driver')->with('fedex')->andReturn($fedexDriver);
        $shippingManager->shouldReceive('driver')->with('ups')->andReturn($upsDriver);

        $fedexRates = [
            new RateQuoteData(carrier: 'fedex', service: 'ground', rate: 1500, currency: 'USD', estimatedDays: 3),
            new RateQuoteData(carrier: 'fedex', service: 'express', rate: 2500, currency: 'USD', estimatedDays: 1),
        ];

        $upsRates = [
            new RateQuoteData(carrier: 'ups', service: 'ground', rate: 1400, currency: 'USD', estimatedDays: 4),
        ];

        Concurrency::shouldReceive('run')
            ->once()
            ->andReturn([
                'fedex' => $fedexRates,
                'ups' => $upsRates,
            ]);

        $engine = new RateShoppingEngine($shippingManager, [
            'cache_ttl' => 0,
            'strategy' => 'cheapest',
        ]);

        $origin = new AddressData(
            name: 'Origin',
            phone: '123-456-7890',
            line1: '123 Origin St',
            postcode: '12345',
            country: 'US',
            city: 'Origin City',
            state: 'OS'
        );

        $destination = new AddressData(
            name: 'Destination',
            phone: '987-654-3210',
            line1: '456 Dest St',
            postcode: '67890',
            country: 'US',
            city: 'Dest City',
            state: 'DS'
        );

        $packages = [
            new PackageData(1000, 10, 5, 5, 500, 'box', 1),
        ];

        $shippingManager->shouldReceive('getAvailableDrivers')
            ->andReturn(['fedex', 'ups']);

        $rates = $engine->getAllRates($origin, $destination, $packages);

        expect($rates)->toBeArray();
        expect($rates)->toHaveCount(3);
        expect($rates[0]->carrier)->toBe('ups');
        expect($rates[0]->rate)->toBe(1400);
    });

    it('can get best rate using selection strategy', function (): void {
        $shippingManager = Mockery::mock(ShippingManager::class);

        $fedexDriver = Mockery::mock(ShippingDriverInterface::class);
        $upsDriver = Mockery::mock(ShippingDriverInterface::class);

        $fedexDriver->shouldReceive('getCarrierCode')->andReturn('fedex');
        $upsDriver->shouldReceive('getCarrierCode')->andReturn('ups');

        $fedexDriver->shouldReceive('servicesDestination')->andReturn(true);
        $upsDriver->shouldReceive('servicesDestination')->andReturn(true);

        $shippingManager->shouldReceive('hasDriver')->with('fedex')->andReturn(true);
        $shippingManager->shouldReceive('hasDriver')->with('ups')->andReturn(true);
        $shippingManager->shouldReceive('driver')->with('fedex')->andReturn($fedexDriver);
        $shippingManager->shouldReceive('driver')->with('ups')->andReturn($upsDriver);

        Concurrency::shouldReceive('run')
            ->once()
            ->andReturn([
                'fedex' => [
                    new RateQuoteData(carrier: 'fedex', service: 'ground', rate: 1500, currency: 'USD', estimatedDays: 3),
                ],
                'ups' => [
                    new RateQuoteData(carrier: 'ups', service: 'ground', rate: 1400, currency: 'USD', estimatedDays: 4),
                ],
            ]);

        $engine = new RateShoppingEngine($shippingManager, [
            'cache_ttl' => 0,
            'strategy' => 'cheapest',
        ]);

        $origin = new AddressData(
            name: 'Origin',
            phone: '123-456-7890',
            line1: '123 Origin St',
            postcode: '12345',
            country: 'US',
            city: 'Origin City',
            state: 'OS'
        );

        $destination = new AddressData(
            name: 'Destination',
            phone: '987-654-3210',
            line1: '456 Dest St',
            postcode: '67890',
            country: 'US',
            city: 'Dest City',
            state: 'DS'
        );

        $packages = [
            new PackageData(1000, 10, 5, 5, 500, 'box', 1),
        ];

        $shippingManager->shouldReceive('getAvailableDrivers')
            ->andReturn(['fedex', 'ups']);

        $bestRate = $engine->getBestRate($origin, $destination, $packages);

        expect($bestRate)->toBeInstanceOf(RateQuoteData::class);
        expect($bestRate->carrier)->toBe('ups');
        expect($bestRate->rate)->toBe(1400);
    });

    it('can set custom strategy', function (): void {
        $shippingManager = Mockery::mock(ShippingManager::class);
        $engine = new RateShoppingEngine($shippingManager, ['cache_ttl' => 0]);

        $strategy = Mockery::mock(RateSelectionStrategyInterface::class);
        $strategy->shouldReceive('select')->andReturn(null);

        $result = $engine->setStrategy($strategy);

        expect($result)->toBe($engine);
    });

    it('can clear cache', function (): void {
        config(['cache.default' => 'array']);

        $shippingManager = Mockery::mock(ShippingManager::class);
        $engine = new RateShoppingEngine($shippingManager, ['cache_ttl' => 300]);

        $cache = new RateCache;
        $tags = ['shipping', 'shipping:rates'];
        $rates = static fn (int $amount): array => [
            new RateQuoteData(carrier: 'fedex', service: 'ground', rate: $amount, currency: 'USD', estimatedDays: 3),
        ];

        expect($cache->remember($tags, 'clear-cache-probe', 300, fn (): array => $rates(500))[0]->rate)->toBe(500);

        $engine->clearCache();

        expect($cache->remember($tags, 'clear-cache-probe', 300, fn (): array => $rates(700))[0]->rate)->toBe(700);
    });

    it('returns fallback rate when no carriers available', function (): void {
        $shippingManager = Mockery::mock(ShippingManager::class);

        $manualDriver = Mockery::mock(ShippingDriverInterface::class);
        $manualDriver->shouldReceive('getCarrierCode')->andReturn('manual');
        $manualDriver->shouldReceive('servicesDestination')->andReturn(true);

        $shippingManager->shouldReceive('hasDriver')->with('manual')->andReturn(true);
        $shippingManager->shouldReceive('driver')->with('manual')->andReturn($manualDriver);

        $engine = new RateShoppingEngine($shippingManager, [
            'cache_ttl' => 0,
            'fallback_to_manual' => true,
        ]);

        $origin = new AddressData(
            name: 'Origin',
            phone: '123-456-7890',
            line1: '123 Origin St',
            postcode: '12345',
            country: 'US',
            city: 'Origin City',
            state: 'OS'
        );

        $destination = new AddressData(
            name: 'Destination',
            phone: '987-654-3210',
            line1: '456 Dest St',
            postcode: '67890',
            country: 'US',
            city: 'Dest City',
            state: 'DS'
        );

        $packages = [
            new PackageData(1000, 10, 5, 5, 500, 'box', 1),
        ];

        $fallbackRates = [
            new RateQuoteData(carrier: 'manual', service: 'standard', rate: 500, currency: 'USD', estimatedDays: 7),
        ];

        $manualDriver->shouldReceive('getRates')
            ->andReturn($fallbackRates);

        $shippingManager->shouldReceive('getAvailableDrivers')
            ->andReturn([]);

        $bestRate = $engine->getBestRate($origin, $destination, $packages);

        expect($bestRate)->toBeInstanceOf(RateQuoteData::class);
        expect($bestRate->carrier)->toBe('manual');
        expect($bestRate->rate)->toBe(500);
    });

    it('returns null when fallback is disabled and no carriers available', function (): void {
        $shippingManager = Mockery::mock(ShippingManager::class);

        $engine = new RateShoppingEngine($shippingManager, [
            'cache_ttl' => 0,
            'fallback_to_manual' => false,
        ]);

        $origin = new AddressData(
            name: 'Origin',
            phone: '123-456-7890',
            line1: '123 Origin St',
            postcode: '12345',
            country: 'US',
            city: 'Origin City',
            state: 'OS'
        );

        $destination = new AddressData(
            name: 'Destination',
            phone: '987-654-3210',
            line1: '456 Dest St',
            postcode: '67890',
            country: 'US',
            city: 'Dest City',
            state: 'DS'
        );

        $packages = [
            new PackageData(1000, 10, 5, 5, 500, 'box', 1),
        ];

        $shippingManager->shouldReceive('getAvailableDrivers')
            ->andReturn([]);

        $bestRate = $engine->getBestRate($origin, $destination, $packages);

        expect($bestRate)->toBeNull();
    });

    it('uses fastest strategy when configured', function (): void {
        $shippingManager = Mockery::mock(ShippingManager::class);

        $fedexDriver = Mockery::mock(ShippingDriverInterface::class);
        $fedexDriver->shouldReceive('getCarrierCode')->andReturn('fedex');

        Concurrency::shouldReceive('run')
            ->once()
            ->andReturn([
                'fedex' => [
                    new RateQuoteData(carrier: 'fedex', service: 'ground', rate: 1000, currency: 'USD', estimatedDays: 5),
                    new RateQuoteData(carrier: 'fedex', service: 'express', rate: 2500, currency: 'USD', estimatedDays: 1),
                ],
            ]);

        $engine = new RateShoppingEngine($shippingManager, [
            'cache_ttl' => 0,
            'strategy' => 'fastest',
        ]);

        $origin = new AddressData(
            name: 'Origin',
            phone: '123-456-7890',
            line1: '123 Origin St',
            postcode: '12345',
            country: 'US',
            city: 'Origin City',
            state: 'OS'
        );

        $destination = new AddressData(
            name: 'Destination',
            phone: '987-654-3210',
            line1: '456 Dest St',
            postcode: '67890',
            country: 'US',
            city: 'Dest City',
            state: 'DS'
        );

        $packages = [
            new PackageData(1000, 10, 5, 5, 500, 'box', 1),
        ];

        $shippingManager->shouldReceive('getAvailableDrivers')
            ->andReturn(['fedex']);

        $bestRate = $engine->getBestRate($origin, $destination, $packages);

        expect($bestRate)->toBeInstanceOf(RateQuoteData::class);
        expect($bestRate->service)->toBe('express');
        expect($bestRate->estimatedDays)->toBe(1);
    });

    it('uses preferred carrier strategy when configured', function (): void {
        $shippingManager = Mockery::mock(ShippingManager::class);

        $fedexDriver = Mockery::mock(ShippingDriverInterface::class);
        $upsDriver = Mockery::mock(ShippingDriverInterface::class);
        $fedexDriver->shouldReceive('getCarrierCode')->andReturn('fedex');
        $upsDriver->shouldReceive('getCarrierCode')->andReturn('ups');

        Concurrency::shouldReceive('run')
            ->once()
            ->andReturn([
                'fedex' => [
                    new RateQuoteData(carrier: 'fedex', service: 'ground', rate: 1500, currency: 'USD', estimatedDays: 3),
                ],
                'ups' => [
                    new RateQuoteData(carrier: 'ups', service: 'ground', rate: 1000, currency: 'USD', estimatedDays: 4),
                ],
            ]);

        $engine = new RateShoppingEngine($shippingManager, [
            'cache_ttl' => 0,
            'strategy' => 'preferred',
            'carrier_priority' => ['fedex' => 1, 'ups' => 2],
        ]);

        $origin = new AddressData(
            name: 'Origin',
            phone: '123-456-7890',
            line1: '123 Origin St',
            postcode: '12345',
            country: 'US',
            city: 'Origin City',
            state: 'OS'
        );

        $destination = new AddressData(
            name: 'Destination',
            phone: '987-654-3210',
            line1: '456 Dest St',
            postcode: '67890',
            country: 'US',
            city: 'Dest City',
            state: 'DS'
        );

        $packages = [
            new PackageData(1000, 10, 5, 5, 500, 'box', 1),
        ];

        $shippingManager->shouldReceive('getAvailableDrivers')
            ->andReturn(['fedex', 'ups']);

        $bestRate = $engine->getBestRate($origin, $destination, $packages);

        expect($bestRate)->toBeInstanceOf(RateQuoteData::class);
        expect($bestRate->carrier)->toBe('fedex');
    });

    it('uses caching when cache_ttl is positive', function (): void {
        $shippingManager = Mockery::mock(ShippingManager::class);

        $fedexDriver = Mockery::mock(ShippingDriverInterface::class);
        $fedexDriver->shouldReceive('getCarrierCode')->andReturn('fedex');

        $engine = new RateShoppingEngine($shippingManager, [
            'cache_ttl' => 300,
            'strategy' => 'cheapest',
        ]);

        $origin = new AddressData(
            name: 'Origin',
            phone: '123-456-7890',
            line1: '123 Origin St',
            postcode: '12345',
            country: 'US',
            city: 'Origin City',
            state: 'OS'
        );

        $destination = new AddressData(
            name: 'Destination',
            phone: '987-654-3210',
            line1: '456 Dest St',
            postcode: '67890',
            country: 'US',
            city: 'Dest City',
            state: 'DS'
        );

        $packages = [
            new PackageData(1000, 10, 5, 5, 500, 'box', 1),
        ];

        $rates = [
            new RateQuoteData(carrier: 'fedex', service: 'ground', rate: 1000, currency: 'USD', estimatedDays: 3),
        ];

        $cacheRepository = Mockery::mock(Repository::class);
        $cacheRepository->shouldReceive('get')->with('shipping:rates:configuration-generation')->once()->andReturn('configuration-generation');
        $cacheRepository->shouldReceive('get')->with('shipping:rates:generation:' . hash('sha256', 'shipping|shipping:rates'))->once()->andReturn('test-generation');

        Cache::shouldReceive('store')
            ->with('shipping-rate-cache')
            ->andReturn($cacheRepository);

        $cacheRepository->shouldReceive('remember')
            ->once()
            ->andReturn($rates);

        $shippingManager->shouldReceive('getAvailableDrivers')
            ->never();

        $result = $engine->getAllRates($origin, $destination, $packages);

        expect($result)->toHaveCount(1);
    });

    it('gets rates from specific carriers only', function (): void {
        $shippingManager = Mockery::mock(ShippingManager::class);

        $fedexDriver = Mockery::mock(ShippingDriverInterface::class);
        $fedexDriver->shouldReceive('servicesDestination')->andReturn(true);
        $fedexDriver->shouldReceive('getRates')->andReturn([
            new RateQuoteData(carrier: 'fedex', service: 'ground', rate: 1500, currency: 'USD', estimatedDays: 3),
        ]);

        $shippingManager->shouldReceive('hasDriver')->with('fedex')->andReturn(true);
        $shippingManager->shouldReceive('hasDriver')->with('ups')->andReturn(false);
        $shippingManager->shouldReceive('driver')->with('fedex')->andReturn($fedexDriver);

        $engine = new RateShoppingEngine($shippingManager, ['cache_ttl' => 0]);

        $origin = new AddressData(
            name: 'Origin',
            phone: '123-456-7890',
            line1: '123 Origin St',
            postcode: '12345',
            country: 'US',
            city: 'Origin City',
            state: 'OS'
        );

        $destination = new AddressData(
            name: 'Destination',
            phone: '987-654-3210',
            line1: '456 Dest St',
            postcode: '67890',
            country: 'US',
            city: 'Dest City',
            state: 'DS'
        );

        $packages = [
            new PackageData(1000, 10, 5, 5, 500, 'box', 1),
        ];

        $rates = $engine->getRatesFromCarriers(['fedex', 'ups'], $origin, $destination, $packages);

        expect($rates)->toHaveCount(1);
        expect($rates[0]->carrier)->toBe('fedex');
    });

    it('skips carriers that do not service destination in getRatesFromCarriers', function (): void {
        $shippingManager = Mockery::mock(ShippingManager::class);

        $fedexDriver = Mockery::mock(ShippingDriverInterface::class);
        $fedexDriver->shouldReceive('servicesDestination')->andReturn(false);

        $shippingManager->shouldReceive('hasDriver')->with('fedex')->andReturn(true);
        $shippingManager->shouldReceive('driver')->with('fedex')->andReturn($fedexDriver);

        $engine = new RateShoppingEngine($shippingManager, ['cache_ttl' => 0]);

        $origin = new AddressData(
            name: 'Origin',
            phone: '123-456-7890',
            line1: '123 Origin St',
            postcode: '12345',
            country: 'US',
            city: 'Origin City',
            state: 'OS'
        );

        $destination = new AddressData(
            name: 'Destination',
            phone: '987-654-3210',
            line1: '456 Dest St',
            postcode: '67890',
            country: 'US',
            city: 'Dest City',
            state: 'DS'
        );

        $packages = [
            new PackageData(1000, 10, 5, 5, 500, 'box', 1),
        ];

        $rates = $engine->getRatesFromCarriers(['fedex'], $origin, $destination, $packages);

        expect($rates)->toBeEmpty();
    });

    it('handles carrier errors in getRatesFromCarriers gracefully', function (): void {
        $shippingManager = Mockery::mock(ShippingManager::class);

        $fedexDriver = Mockery::mock(ShippingDriverInterface::class);
        $fedexDriver->shouldReceive('servicesDestination')->andReturn(true);
        $fedexDriver->shouldReceive('getRates')->andThrow(new Exception('API Error'));

        $shippingManager->shouldReceive('hasDriver')->with('fedex')->andReturn(true);
        $shippingManager->shouldReceive('driver')->with('fedex')->andReturn($fedexDriver);

        $engine = new RateShoppingEngine($shippingManager, ['cache_ttl' => 0]);

        $origin = new AddressData(
            name: 'Origin',
            phone: '123-456-7890',
            line1: '123 Origin St',
            postcode: '12345',
            country: 'US',
            city: 'Origin City',
            state: 'OS'
        );

        $destination = new AddressData(
            name: 'Destination',
            phone: '987-654-3210',
            line1: '456 Dest St',
            postcode: '67890',
            country: 'US',
            city: 'Dest City',
            state: 'DS'
        );

        $packages = [
            new PackageData(1000, 10, 5, 5, 500, 'box', 1),
        ];

        $rates = $engine->getRatesFromCarriers(['fedex'], $origin, $destination, $packages);

        expect($rates)->toBeEmpty();
    });

    it('falls back to sequential rate fetching when options are not concurrency-safe', function (): void {
        $shippingManager = Mockery::mock(ShippingManager::class);

        $fedexDriver = Mockery::mock(ShippingDriverInterface::class);
        $fedexDriver->shouldReceive('getCarrierCode')->andReturn('fedex');
        $fedexDriver->shouldReceive('servicesDestination')->andReturn(true);
        $fedexDriver->shouldReceive('getRates')->andReturn([
            new RateQuoteData(carrier: 'fedex', service: 'ground', rate: 1500, currency: 'USD', estimatedDays: 3),
        ]);

        $shippingManager->shouldReceive('getAvailableDrivers')->andReturn(['fedex']);
        $shippingManager->shouldReceive('hasDriver')->with('fedex')->andReturn(true);
        $shippingManager->shouldReceive('driver')->with('fedex')->andReturn($fedexDriver);

        Concurrency::shouldReceive('run')->never();

        $engine = new RateShoppingEngine($shippingManager, [
            'cache_ttl' => 0,
        ]);

        $origin = new AddressData(
            name: 'Origin',
            phone: '123-456-7890',
            line1: '123 Origin St',
            postcode: '12345',
            country: 'US'
        );

        $destination = new AddressData(
            name: 'Destination',
            phone: '987-654-3210',
            line1: '456 Dest St',
            postcode: '67890',
            country: 'US'
        );

        $packages = [new PackageData(1000, 10, 5, 5, 500, 'box', 1)];

        $unsafeOptions = ['note' => (object) ['x' => 1]];

        $rates = $engine->getAllRates($origin, $destination, $packages, $unsafeOptions);

        expect($rates)->toHaveCount(1);
        expect($rates[0]->carrier)->toBe('fedex');
    });
});

it('partitions shipping rate cache keys by owner', function (): void {
    config()->set('shipping.owner.enabled', true);

    $ownerA = User::query()->create([
        'name' => 'Shipping Cache Owner A',
        'email' => 'shipping-cache-a@example.test',
        'password' => 'secret',
    ]);
    $ownerB = User::query()->create([
        'name' => 'Shipping Cache Owner B',
        'email' => 'shipping-cache-b@example.test',
        'password' => 'secret',
    ]);

    $engine = new class(Mockery::mock(ShippingManager::class), []) extends RateShoppingEngine
    {
        public function exposedCacheKey(AddressData $origin, AddressData $destination, array $packages): ?string
        {
            return $this->buildCacheKey($origin, $destination, $packages);
        }
    };

    $origin = new AddressData(name: 'Origin', phone: '1', line1: 'Origin', postcode: '40000', country: 'MY');
    $destination = new AddressData(name: 'Destination', phone: '2', line1: 'Destination', postcode: '50000', country: 'MY');
    $packages = [new PackageData(1000, 10, 10, 10, 1000, 'box', 1)];

    $keyA = OwnerContext::withOwner(
        $ownerA,
        fn (): ?string => $engine->exposedCacheKey($origin, $destination, $packages),
    );
    $keyB = OwnerContext::withOwner(
        $ownerB,
        fn (): ?string => $engine->exposedCacheKey($origin, $destination, $packages),
    );

    expect($keyA)->not->toBeNull()
        ->and($keyB)->not->toBeNull()
        ->and($keyA)->not->toBe($keyB);
});

it('does not reuse a rate cache key for different shipment details', function (): void {
    config()->set('shipping.owner.enabled', false);

    $engine = new class(Mockery::mock(ShippingManager::class), []) extends RateShoppingEngine
    {
        public function exposedCacheKey(AddressData $origin, AddressData $destination, array $packages): ?string
        {
            return $this->buildCacheKey($origin, $destination, $packages);
        }
    };

    $origin = new AddressData(name: 'Origin', phone: '1', line1: 'Origin', postcode: '40000', country: 'MY');
    $destinationA = new AddressData(name: 'Destination', phone: '2', line1: 'Street A', postcode: '50000', country: 'MY');
    $destinationB = new AddressData(name: 'Destination', phone: '2', line1: 'Street B', postcode: '50000', country: 'MY');
    $compactPackage = [new PackageData(1000, 10, 10, 10, 1000, 'box', 1)];
    $oversizedPackage = [new PackageData(1000, 100, 1, 10, 1000, 'box', 1)];

    $baseKey = $engine->exposedCacheKey($origin, $destinationA, $compactPackage);
    $differentAddressKey = $engine->exposedCacheKey($origin, $destinationB, $compactPackage);
    $differentDimensionsKey = $engine->exposedCacheKey($origin, $destinationA, $oversizedPackage);

    expect($baseKey)->not->toBe($differentAddressKey)
        ->and($baseKey)->not->toBe($differentDimensionsKey);
});

it('uses balanced strategy when configured rather than choosing the cheapest quote', function (): void {
    config(['shipping.owner.enabled' => false]);
    $manager = Mockery::mock(ShippingManager::class);
    $manager->shouldReceive('getAvailableDrivers')->once()->andReturn(['carrier']);
    Concurrency::shouldReceive('run')->once()->andReturn([
        'carrier' => [
            new RateQuoteData(carrier: 'carrier', service: 'fast', rate: 2000, currency: 'MYR', estimatedDays: 1),
            new RateQuoteData(carrier: 'carrier', service: 'balanced', rate: 1000, currency: 'MYR', estimatedDays: 2),
            new RateQuoteData(carrier: 'carrier', service: 'cheap', rate: 500, currency: 'MYR', estimatedDays: 7),
        ],
    ]);

    $engine = new RateShoppingEngine($manager, ['strategy' => 'balanced', 'cache_ttl' => 0, 'circuit_failure_threshold' => 0]);
    $address = new AddressData(name: 'Test', phone: '123456', line1: 'Test Road', postcode: '50000');

    expect($engine->getBestRate($address, $address, [new PackageData(weight: 1000)])?->service)->toBe('balanced');
});
