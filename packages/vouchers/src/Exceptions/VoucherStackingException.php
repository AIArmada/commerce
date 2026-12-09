<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Exceptions;

use AIArmada\Vouchers\Conditions\VoucherCondition;
use AIArmada\Vouchers\Stacking\StackingDecision;

class VoucherStackingException extends VoucherException
{
    private ?VoucherCondition $conflictsWith = null;

    private ?VoucherCondition $suggestedReplacement = null;

    public static function fromDecision(StackingDecision $decision): self
    {
        $exception = new self($decision->getReason());
        $exception->conflictsWith = $decision->conflictsWith;
        $exception->suggestedReplacement = $decision->suggestedReplacement;

        return $exception;
    }

    public static function maxVouchersExceeded(int $max): self
    {
        return new self("Maximum of {$max} voucher(s) allowed per cart.");
    }

    public static function stackingNotAllowed(): self
    {
        return new self('Voucher stacking is not allowed.');
    }

    public static function mutuallyExclusive(string $newCode, string $existingCode): self
    {
        return new self(
            "Voucher '{$newCode}' cannot be combined with '{$existingCode}'."
        );
    }

    public function getConflictingVoucher(): ?VoucherCondition
    {
        return $this->conflictsWith;
    }

    public function getSuggestedReplacement(): ?VoucherCondition
    {
        return $this->suggestedReplacement;
    }

    public function hasConflict(): bool
    {
        return $this->conflictsWith !== null;
    }

    public function hasSuggestedReplacement(): bool
    {
        return $this->suggestedReplacement !== null;
    }
}
