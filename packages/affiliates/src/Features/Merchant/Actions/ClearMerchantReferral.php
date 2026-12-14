<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Merchant\Actions;

use Illuminate\Contracts\Session\Session;

final class ClearMerchantReferral
{
    public function execute(Session $session): void
    {
        $key = (string) config('affiliates.merchant.session_key', 'affiliate_network.link_code');

        $session->forget([$key, $key . '_clicked_at', $key . '_sub_ids', $key . '_click_id']);
    }
}
