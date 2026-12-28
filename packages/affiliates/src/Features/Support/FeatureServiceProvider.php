<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Support;

use AIArmada\Affiliates\Contracts\AffiliateRemovalGuard;
use AIArmada\Affiliates\Features\Support\Models\AffiliateSupportTicket;
use AIArmada\Affiliates\Features\Support\Policies\AffiliateSupportTicketPolicy;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(Api\SupportTicketApi::class, Queries\SupportTicketGateway::class);
        $app->tag([Queries\SupportAffiliateRemovalGuard::class], AffiliateRemovalGuard::class);
    }

    public function boot(): void
    {
        if (Gate::getPolicyFor(AffiliateSupportTicket::class) === null) {
            Gate::policy(AffiliateSupportTicket::class, AffiliateSupportTicketPolicy::class);
        }

        Relation::morphMap([
            'affiliate_support_message' => Models\AffiliateSupportMessage::class,
            'affiliate_support_ticket' => AffiliateSupportTicket::class,
        ]);
    }
}
