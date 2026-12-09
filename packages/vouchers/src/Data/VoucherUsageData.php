<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Data;

use DateTimeImmutable;

final readonly class VoucherUsageData
{
    public const CHANNEL_AUTOMATIC = 'automatic';

    public const CHANNEL_MANUAL = 'manual';

    public const CHANNEL_API = 'api';

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function __construct(
        public string $id,
        public string $voucherId,
        public int $discountAmount,
        public string $currency,
        public ?string $channel,
        public ?string $redeemedByType,
        public ?string $redeemedById,
        public DateTimeImmutable $usedAt,
        public ?array $metadata,
        public ?string $notes,
        public ?string $voucherCode = null,
        public string $userIdentifier = 'N/A',
        public ?string $cartIdentifier = null,
        public bool $isOrderRedemption = false,
        public bool $hasRedeemedBy = false,
        public ?string $redeemedByName = null,
        public ?string $redeemedByEmail = null,
        public ?string $redeemedByOrderNumber = null,
    ) {}
}
