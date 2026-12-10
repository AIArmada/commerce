<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Tax;

use AIArmada\Affiliates\Contracts\AffiliateRemovalGuard;
use AIArmada\Affiliates\Features\Tax\Api\TaxDocumentApi;
use AIArmada\Affiliates\Features\Tax\Queries\TaxDocumentGateway;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(TaxDocumentApi::class, TaxDocumentGateway::class);
        $app->tag([Queries\TaxAffiliateRemovalGuard::class], AffiliateRemovalGuard::class);
    }
}
