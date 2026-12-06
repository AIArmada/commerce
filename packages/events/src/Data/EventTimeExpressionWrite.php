<?php

declare(strict_types=1);

namespace AIArmada\Events\Data;

use DateTimeInterface;

final readonly class EventTimeExpressionWrite
{
    /** @param array<string, mixed>|null $metadata */
    public function __construct(
        public string $timeMode,
        public ?string $anchorCode,
        public ?string $relation,
        public ?int $offsetMinutes,
        public ?string $displayLabel,
        public ?string $resolverClass,
        public ?DateTimeInterface $resolvedStartsAt,
        public ?array $metadata = null,
    ) {}
}
