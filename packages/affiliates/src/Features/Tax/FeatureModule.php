<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Tax;

use AIArmada\Affiliates\Contracts\AffiliateRemovalGuard;
use AIArmada\Affiliates\Features\Tax\Api\TaxDocumentApi;
use AIArmada\Affiliates\Features\Tax\Queries\TaxDocumentGateway;
use AIArmada\Affiliates\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Relations\Relation;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $disks = config('filesystems.disks', []);
        $configuredDisk = (string) (config('affiliates.tax.storage_disk') ?? 'local');

        if (is_array($disks)
            && ! isset($disks['affiliate-tax-documents'])
            && isset($disks[$configuredDisk])
            && is_array($disks[$configuredDisk])) {
            $diskConfig = $disks[$configuredDisk];
            unset($diskConfig['url']);
            $diskConfig['serve'] = false;
            config(['filesystems.disks.affiliate-tax-documents' => $diskConfig]);
        }

        $app->bind(TaxDocumentApi::class, TaxDocumentGateway::class);
        $app->tag([Queries\TaxAffiliateRemovalGuard::class], AffiliateRemovalGuard::class);
    }

    public function boot(Application $app): void
    {
        Relation::morphMap([
            'affiliate_tax_document' => Models\AffiliateTaxDocument::class,
        ], true);
    }
}
