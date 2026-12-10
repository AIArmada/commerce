<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Payouts\Api;

interface PayoutSettingsAdministration
{
    /**
     * @param  array<string, mixed>  $state
     * @return list<string>
     */
    public function execute(array $state): array;
}
