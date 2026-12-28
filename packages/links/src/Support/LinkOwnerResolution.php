<?php

declare(strict_types=1);

namespace AIArmada\Links\Support;

use Illuminate\Database\Eloquent\Model;

final readonly class LinkOwnerResolution
{
    public function __construct(
        public bool $valid,
        public ?Model $owner,
    ) {}
}
