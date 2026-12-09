<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Exceptions;

use AIArmada\CashierChip\Invoice\Invoice;
use Illuminate\Database\Eloquent\Model;

class InvalidInvoice extends CashierChipException
{
    public static function invalidOwner(Invoice $invoice, Model $owner): self
    {
        $chipId = null;

        if (method_exists($owner, 'chipId')) {
            $resolvedChipId = $owner->chipId();
            $chipId = is_string($resolvedChipId) && $resolvedChipId !== '' ? $resolvedChipId : null;
        }

        $chipId ??= $owner->getAttribute('chip_id');
        $chipId = is_scalar($chipId) && $chipId !== '' ? (string) $chipId : (string) $owner->getKey();

        return new self("The invoice `{$invoice->id()}` does not belong to this customer `{$chipId}`.");
    }

    public static function notFound(string $invoiceId): self
    {
        return new self("The invoice `{$invoiceId}` was not found.");
    }

    public static function invalidStatus(string $invoiceId, string $status): self
    {
        return new self("The invoice `{$invoiceId}` has an invalid status `{$status}`.");
    }
}
