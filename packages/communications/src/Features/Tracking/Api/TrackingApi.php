<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Tracking\Api;

interface TrackingApi
{
    /** @return class-string */
    public function tokenModelClass(): string;
}
