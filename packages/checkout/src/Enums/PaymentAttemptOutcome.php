<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Enums;

enum PaymentAttemptOutcome: string
{
    case NewGeneration = 'new_generation';

    case Reconcile = 'reconcile';

    case DefinitiveFailure = 'definitive_failure';

    case Recorded = 'recorded';

    public function requiresNewAttemptBudget(): bool
    {
        return $this === self::NewGeneration || $this === self::DefinitiveFailure;
    }
}
