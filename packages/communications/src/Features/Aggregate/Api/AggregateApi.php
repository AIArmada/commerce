<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Aggregate\Api;

interface AggregateApi
{
    public function batchModelClass(): string;

    public function threadModelClass(): string;
}
