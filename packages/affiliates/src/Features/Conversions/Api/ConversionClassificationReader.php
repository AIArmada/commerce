<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

interface ConversionClassificationReader
{
    /**
     * Resolve authoritative merchant purchase history and validated renewal
     * evidence for an event from the owning source.
     *
     * Implementations must scope by owner and customer identity, exclude the
     * same event, count only qualifying paid/completed purchases, and return
     * null or Unknown when authoritative evidence is unavailable. Renewal
     * evidence must be verified against the owning subscription/renewal source.
     */
    public function resolve(ConversionClassificationQuery $query): ?ConversionClassificationEvidence;
}
