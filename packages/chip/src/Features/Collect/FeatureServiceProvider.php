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
use AIArmada\Chip\Services\ChipCollectService;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ChipCustomerDirectory::class, function ($app): ChipCustomerDirectory {
            return new ChipCustomerDirectory(
                $app->make(ChipCollectService::class)
            );
        });

        $this->app->alias(ChipCustomerDirectory::class, ChipCustomerDirectoryInterface::class);

        $this->app->bind(PurchaseOperations::class, PurchasesApi::class);
        $this->app->bind(ClientOperations::class, ClientsApi::class);
        $this->app->bind(PurchaseMirror::class, StoreChipWebhookPayload::class);
        $this->app->bind(RefundStateSynchronizer::class, SyncPurchaseRefundState::class);
        $this->app->bind(PurchaseWebhookState::class, ApplyPurchaseWebhookState::class);
        $this->app->bind(PurchaseAnalytics::class, LocalAnalyticsService::class);
        $this->app->bind(PurchaseInvoiceOperations::class, PurchaseInvoiceActions::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                PruneIdempotencyStubsCommand::class,
                SyncChipRecordsFromApiCommand::class,
            ]);
        }
    }
}
