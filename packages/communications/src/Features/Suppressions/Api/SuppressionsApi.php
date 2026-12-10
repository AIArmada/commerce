<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Suppressions\Api;

interface SuppressionsApi
{
    public function suppressionModelClass(): string;
}
