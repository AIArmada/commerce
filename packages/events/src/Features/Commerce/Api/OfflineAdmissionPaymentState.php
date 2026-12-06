<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Api;

enum OfflineAdmissionPaymentState: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
}
