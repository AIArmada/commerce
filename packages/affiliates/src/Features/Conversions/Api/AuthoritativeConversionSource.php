<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

interface AuthoritativeConversionSource
{
    /**
     * Expected merchant-side sales the affiliates engine should have recorded.
     *
     * Each row: external_reference (string), affiliate_id (string),
     * value_minor (int), commission_minor (int), currency (string),
     * refunded_value_minor (int|null), refunded_commission_minor (int|null),
     * occurred_at (string|null), program_id (string|null), owner_type (string|null),
     * owner_id (string|null), event_type (string|null), conversion_type (string|null),
     * channel (string|null), origin (string|null), source_scope (string|null),
     * source_ref (string|null), accepted_external_leg_id (string|null),
     * scope_reference (string|null), claimant_reference (string|null).
     *
     * @return iterable<array<string, mixed>>
     */
    public function expectedSales(): iterable;
}
