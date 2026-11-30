<?php

declare(strict_types=1);

namespace AIArmada\Tax\Contracts;

interface GrossTaxBasisInterface
{
    /**
     * Whether the selected supply's statutory rate is measured against gross
     * consideration rather than the net taxable base.
     *
     * @param  array<string, mixed>  $context
     */
    public function usesGrossTaxBasis(string $taxClass, array $context): bool;
}
