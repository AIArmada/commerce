<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Data;

final readonly class NetworkPostbackResult
{
    /**
     * @param  array{winner: string, reason: string}|null  $decision
     * @param  array<string, mixed>|null  $body
     */
    public function __construct(
        public bool $ok,
        public ?int $status = null,
        public ?array $decision = null,
        public ?string $legStatus = null,
        public ?bool $duplicate = null,
        public ?array $body = null,
        public ?string $error = null,
    ) {}
}
