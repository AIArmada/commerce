<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Api;

use InvalidArgumentException;

final readonly class ProgramParticipationScope
{
    public function __construct(
        public string $scopeReference,
        public string $agreementReference,
        public string $operatorReference,
    ) {
        foreach ([$scopeReference, $agreementReference, $operatorReference] as $reference) {
            if (mb_trim($reference) === '' || mb_strlen($reference) > 120 || mb_trim($reference) !== $reference) {
                throw new InvalidArgumentException('Program participation requires exact commercial scope, agreement and operator references.');
            }
        }
    }
}
