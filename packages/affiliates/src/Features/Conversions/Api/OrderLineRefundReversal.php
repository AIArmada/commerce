<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;

interface OrderLineRefundReversal
{
    /**
     * Reverse commission for refunded order lines against the original line basis.
     *
     * @param  list<array{order_line_key: string, quantity: int}>  $refundedLines
     */
    public function reverseLines(string $conversionId, array $refundedLines, string $refundReference): ?AffiliateConversion;
}
