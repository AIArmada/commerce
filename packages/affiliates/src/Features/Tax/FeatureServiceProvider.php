<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Tax;

use AIArmada\Affiliates\Contracts\AffiliateRemovalGuard;
use AIArmada\Affiliates\Features\Tax\Api\TaxDocumentApi;
use AIArmada\Affiliates\Features\Tax\Queries\TaxDocumentGateway;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(TaxDocumentApi::class, TaxDocumentGateway::class);
        $app->tag([Queries\TaxAffiliateRemovalGuard::class], AffiliateRemovalGuard::class);
    }

    public function boot(): void
    {
        Relation::morphMap([
            'affiliate_tax_document' => Models\AffiliateTaxDocument::class,
        ]);
    }
}
