<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\Collect\Actions;

use AIArmada\Chip\Features\Collect\Persistence\PurchaseIdempotencyLedger;
use Illuminate\Support\Facades\DB;

final readonly class ReleasePurchaseIdempotencyReservation
{
    public function __construct(private PurchaseIdempotencyLedger $ledger) {}

    public function handle(string $reservationId): bool
    {
        return DB::transaction(fn (): bool => $this->ledger->releaseReconciledReservation($reservationId));
    }
}
