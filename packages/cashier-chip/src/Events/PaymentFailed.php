<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PaymentFailed
{
    use Dispatchable;
    use SerializesModels;

    public Model $billable;

    /** @var array<string, mixed> */
    public array $purchase;

    /** @param array<string, mixed> $purchase */
    public function __construct(Model $billable, array $purchase)
    {
        $this->billable = $billable;
        $this->purchase = $purchase;
    }
}
