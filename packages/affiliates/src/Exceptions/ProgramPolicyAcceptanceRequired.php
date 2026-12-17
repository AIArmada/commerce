<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Exceptions;

use LogicException;

final class ProgramPolicyAcceptanceRequired extends LogicException
{
    public function __construct(
        public readonly string $policyVersionId,
        public readonly string $affiliateId,
    ) {
        parent::__construct("Program policy [{$policyVersionId}] acceptance is required before commission can be earned.");
    }
}
