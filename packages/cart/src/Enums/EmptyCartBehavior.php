<?php

declare(strict_types=1);

namespace AIArmada\Cart\Enums;

enum EmptyCartBehavior: string
{
    case Destroy = 'destroy';

    case Clear = 'clear';

    case Preserve = 'preserve';
}
