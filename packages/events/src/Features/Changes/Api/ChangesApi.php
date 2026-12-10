<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Changes\Api;

interface ChangesApi
{
    public function changeLogModelClass(): string;
}
