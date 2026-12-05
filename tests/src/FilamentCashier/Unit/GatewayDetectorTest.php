<?php

declare(strict_types=1);

use AIArmada\Cashier\Support\GatewayDetector;
use Illuminate\Support\Collection;

beforeEach(function (): void {
    config()->set('cashier.gateways', [
        'stripe' => [
            'label' => 'Stripe',
            'icon' => 'heroicon-o-credit-card',
            'color' => 'indigo',
            'dashboard_url' => 'https://dashboard.stripe.com',
        ],
        'chip' => [
            'label' => 'CHIP',
            'icon' => 'heroicon-o-cube',
            'color' => 'emerald',
            'dashboard_url' => 'https://gate.chip-in.asia',
        ],
    ]);
});

it('returns available gateways as a collection', function (): void {
    expect((new GatewayDetector)->availableGateways())->toBeInstanceOf(Collection::class);
});

it('resolves gateway presentation metadata and unknown defaults', function (): void {
    $detector = new GatewayDetector;

    expect($detector->getLabel('stripe'))->toBe('Stripe')
        ->and($detector->getColor('stripe'))->toBe('indigo')
        ->and($detector->getIcon('stripe'))->toBe('heroicon-o-credit-card')
        ->and($detector->getLabel('chip'))->toBe('CHIP')
        ->and($detector->getColor('chip'))->toBe('emerald')
        ->and($detector->getIcon('chip'))->toBe('heroicon-o-cube')
        ->and($detector->getLabel('unknown'))->toBe('Unknown')
        ->and($detector->getColor('unknown'))->toBe('gray')
        ->and($detector->getIcon('unknown'))->toBe('heroicon-o-cube');
});

it('returns gateway options as array', function (): void {
    $detector = new GatewayDetector;

    $options = $detector->getGatewayOptions();

    expect($options)->toBeArray();
});

it('checks if specific gateway is available', function (): void {
    $detector = new GatewayDetector;

    expect($detector->isAvailable('stripe'))->toBeBool();
    expect($detector->isAvailable('chip'))->toBeBool();
    expect($detector->isAvailable('nonexistent'))->toBe(false);
});

it('provides gateway config for stripe', function (): void {
    $detector = new GatewayDetector;

    $config = $detector->getGatewayConfig('stripe');

    expect($config)->toBeArray()
        ->and($config)->toHaveKeys(['label', 'color', 'icon']);
});

it('provides gateway config for chip', function (): void {
    $detector = new GatewayDetector;

    $config = $detector->getGatewayConfig('chip');

    expect($config)->toBeArray()
        ->and($config)->toHaveKeys(['label', 'color', 'icon']);
});
