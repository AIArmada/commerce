<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Merchant\Api;

use Illuminate\Contracts\Session\Session;

interface MerchantReferralReader
{
    public function read(Session $session): ?MerchantReferralContext;

    public function clear(Session $session): void;
}
