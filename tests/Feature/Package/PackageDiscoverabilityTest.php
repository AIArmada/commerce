<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\InventoryTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

uses(InventoryTestCase::class);

it('discovers all core package configs for publishing', function (): void {
    $expectedTags = [
        'cart-config',
        'chip-config',
        'inventory-config',
        'vouchers-config',
        'jnt-config',
        'docs-config',
    ];

    foreach ($expectedTags as $tag) {
        $publishables = Artisan::call('vendor:publish', [
            '--tag' => $tag,
            '--no-interaction' => true,
        ]);

        expect($publishables)->toBe(0)
            ->and(File::exists(config_path(str_replace('-config', '', $tag) . '.php')))
            ->toBeTrue("Config file for {$tag} should exist after package discovery");
    }
})->group('package', 'discovery');

it('discovers all filament plugin configs for publishing', function (): void {
    $expectedTags = [
        'filament-cart-config',
        'filament-chip-config',
        'filament-vouchers-config',
    ];

    foreach ($expectedTags as $tag) {
        $result = Artisan::call('vendor:publish', [
            '--tag' => $tag,
            '--no-interaction' => true,
        ]);

        expect($result)->toBe(0, "Tag {$tag} should be discoverable and publishable")
            ->and(File::exists(config_path(str_replace('-config', '', $tag) . '.php')))
            ->toBeTrue("Config file for {$tag} should exist after package discovery");
    }
})->group('package', 'discovery', 'filament');

it('discovers and runs all package migrations', function (): void {
    $expectedTables = [
        'cart' => ['carts', 'cart_snapshots'],
        'inventory' => ['inventory_movements', 'inventory_reservations'],
        'vouchers' => ['vouchers', 'voucher_usage'],
        'chip' => ['chip_purchases', 'chip_payments'],
        'jnt' => ['jnt_orders'],
        'docs' => ['docs'],
    ];

    foreach ($expectedTables as $package => $tables) {
        foreach ($tables as $table) {
            expect(Schema::hasTable($table))->toBeTrue(
                "Package {$package} migration should have created table '{$table}'"
            );
        }
    }
})->group('package', 'discovery', 'migrations');
