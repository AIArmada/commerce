<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

enum PurchaseHistoryStatus: string
{
    case First = 'first';
    case Repeat = 'repeat';
    case Unknown = 'unknown';
}
