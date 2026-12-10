<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\RecipientRouting\Api;

interface RecipientRoutingApi
{
    public function preferenceModelClass(): string;
}
