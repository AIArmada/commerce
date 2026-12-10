<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Support;

use AIArmada\Affiliates\Contracts\AffiliateRemovalGuard;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(Api\SupportTicketApi::class, Queries\SupportTicketGateway::class);
        $app->tag([Queries\SupportAffiliateRemovalGuard::class], AffiliateRemovalGuard::class);
    }
}
