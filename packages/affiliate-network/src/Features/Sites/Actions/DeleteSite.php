<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Sites\Actions;

use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;

final readonly class DeleteSite
{
    public function execute(AffiliateSite $site): bool
    {
        return (bool) $site->delete();
    }
}
