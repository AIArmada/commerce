<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Contracts;

use AIArmada\Affiliates\Data\ExternalConversion;
use AIArmada\Affiliates\Data\PostedConversion;

/**
 * Merchant ledger seam.
 *
 * Records externally-attributed conversions (marketplace drafts, imported
 * sales) into merchant books. Merchant vocabulary throughout: the engine
 * never names the external system beyond its opaque source key.
 */
interface MerchantLedger
{
    /**
     * Post one external conversion. Idempotent on (source, source scope, external reference, event type):
     * redeliveries return the existing posting without new rows.
     */
    public function postExternalConversion(ExternalConversion $draft): ?PostedConversion;

    public function findPosted(string $source, string $sourceRef): ?PostedConversion;

    /**
     * Retract a posting (merchant refund/void). Settles the posted
     * conversion as not payable with balanced money. Idempotent:
     * re-voiding returns the settled view. Null when never posted.
     */
    public function voidPosted(string $source, string $sourceScope, string $externalReference, string $reason, string $eventType = 'purchase'): ?PostedConversion;

    public function adjustPosted(
        string $source,
        string $sourceScope,
        string $externalReference,
        string $adjustmentReference,
        int $deltaRevenueMinor,
        int $deltaCommissionMinor,
        string $reason,
        string $eventType = 'purchase',
    ): ?PostedConversion;

    public function findPosting(string $source, string $sourceScope, string $externalReference, string $eventType = 'purchase'): ?PostedConversion;

    /**
     * @return array<int, array{commission_currency: string|null, value_minor: int, commission_minor: int, external_reference: string|null, conversion_type: string|null, event_type: string}> Active postings for reconciliation.
     */
    public function postingsForSourceRef(string $source, string $sourceRef): array;

    /**
     * Active postings sharing one external reference, across all origins.
     *
     * Feeds the dual-reporting collision report: the same sale posted
     * by multiple authorities within the same business scope warrants reconciliation.
     *
     * @return array<int, array{origin: string|null, source_scope: string|null, source_ref: string|null, commission_currency: string|null, commission_minor: int, event_type: string}>
     */
    public function postingsForExternalReference(string $externalReference): array;
}
