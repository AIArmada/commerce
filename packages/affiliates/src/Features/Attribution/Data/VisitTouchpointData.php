<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Data;

use Carbon\CarbonImmutable;

final readonly class VisitTouchpointData
{
    public function __construct(
        public string $attributionId,
        public string $affiliateId,
        public string $affiliateCode,
        public ?string $source,
        public ?string $medium,
        public ?string $campaign,
        public ?string $term,
        public ?string $content,
        public ?string $ipAddressHash,
        public string $visitKind,
        public ?string $linkId,
        public ?string $visitorKey,
        public ?string $channel,
        public ?string $origin,
        public ?string $url,
        public ?string $subjectType,
        public ?string $subjectKey,
        public ?string $subjectId,
        public CarbonImmutable $touchedAt,
        public ?string $userAgent,
        public ?string $fingerprint,
    ) {}
}
