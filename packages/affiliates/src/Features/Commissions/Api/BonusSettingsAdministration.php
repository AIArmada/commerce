<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Api;

interface BonusSettingsAdministration
{
    /**
     * @param  array<string, mixed>  $state
     * @return list<string>
     */
    public function execute(array $state): array;
}
