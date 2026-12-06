<?php

declare(strict_types=1);

namespace AIArmada\Chip\Tests\Feature;

use AIArmada\Commerce\Tests\Chip\ChipDatabaseTestCase;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;

abstract class FeatureTestCase extends ChipDatabaseTestCase
{
    use WithFaker;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set([
            'chip.collect.api_key' => 'test_api_key',
            'chip.collect.brand_id' => 'test_brand_id',
            'chip.send.api_key' => 'test_api_key',
            'chip.send.api_secret' => 'test_api_secret',
            'chip.environment' => 'sandbox',
            'chip.webhooks.verify_signature' => false,
            'chip.logging.channel' => 'single',
            'logging.channels.single.driver' => 'single',
            'logging.channels.single.path' => storage_path('logs/laravel.log'),
        ]);

        $this->createWebhookCallsTable();
    }

    protected function createWebhookCallsTable(): void
    {
        if (! Schema::hasTable('webhook_calls')) {
            (require dirname(__DIR__, 4) . '/packages/commerce-support/database/migrations/1970_01_01_000004_create_webhook_calls_table.php.stub')->up();
            (require dirname(__DIR__, 4) . '/packages/chip/database/migrations/2000_07_01_000003_add_chip_webhook_columns_to_webhook_calls_table.php')->up();
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function signWebhookPayload(array $payload): string
    {
        return base64_encode(hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), 'test_secret', true));
    }
}
