<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\Collect;

use AIArmada\Chip\Contracts\ChipCustomerDirectoryInterface;
use AIArmada\Chip\Features\Collect\Actions\ApplyPurchaseWebhookState;
use AIArmada\Chip\Features\Collect\Actions\ClientsApi;
use AIArmada\Chip\Features\Collect\Actions\PurchaseInvoiceActions;
use AIArmada\Chip\Features\Collect\Actions\PurchasesApi;
use AIArmada\Chip\Features\Collect\Actions\StoreChipWebhookPayload;
use AIArmada\Chip\Features\Collect\Actions\SyncPurchaseRefundState;
use AIArmada\Chip\Features\Collect\Api\ClientOperations;
use AIArmada\Chip\Features\Collect\Api\PurchaseAnalytics;
use AIArmada\Chip\Features\Collect\Api\PurchaseInvoiceOperations;
use AIArmada\Chip\Features\Collect\Api\PurchaseMirror;
use AIArmada\Chip\Features\Collect\Api\PurchaseOperations;
use AIArmada\Chip\Features\Collect\Api\PurchaseWebhookState;
use AIArmada\Chip\Features\Collect\Api\RefundStateSynchronizer;
use AIArmada\Chip\Features\Collect\EntryPoints\Commands\PruneIdempotencyStubsCommand;
use AIArmada\Chip\Features\Collect\EntryPoints\Commands\SyncChipRecordsFromApiCommand;
use AIArmada\Chip\Features\Collect\Persistence\ChipCustomerDirectory;
use AIArmada\Chip\Features\Collect\Queries\LocalAnalyticsService;
use AIArmada\Chip\Platform\FeatureModule as FeatureModuleContract;
use AIArmada\Chip\Services\ChipCollectService;
use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Foundation\Application;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $defaultStore = config('cache.default');
        $stores = config('cache.stores', []);

        if (is_array($stores)
            && ! isset($stores['chip-purchase-cache'])
            && is_string($defaultStore)
            && isset($stores[$defaultStore])
            && is_array($stores[$defaultStore])) {
            $stores['chip-purchase-cache'] = $stores[$defaultStore];
            config(['cache.stores' => $stores]);
        }

        $app->bind(PurchaseOperations::class, PurchasesApi::class);
        $app->bind(ClientOperations::class, ClientsApi::class);
        $app->bind(PurchaseMirror::class, StoreChipWebhookPayload::class);
        $app->bind(RefundStateSynchronizer::class, SyncPurchaseRefundState::class);
        $app->bind(PurchaseWebhookState::class, ApplyPurchaseWebhookState::class);
        $app->bind(PurchaseAnalytics::class, LocalAnalyticsService::class);
        $app->bind(PurchaseInvoiceOperations::class, PurchaseInvoiceActions::class);
        $app->singleton(ChipCustomerDirectory::class, function ($app): ChipCustomerDirectory {
            return new ChipCustomerDirectory(
                $app->make(ChipCollectService::class)
            );
        });
        $app->alias(ChipCustomerDirectory::class, ChipCustomerDirectoryInterface::class);
    }

    public function boot(Application $app): void
    {
        Artisan::starting(static function (Artisan $artisan): void {
            $artisan->resolveCommands([
                SyncChipRecordsFromApiCommand::class,
                PruneIdempotencyStubsCommand::class,
            ]);
        });
    }
}
