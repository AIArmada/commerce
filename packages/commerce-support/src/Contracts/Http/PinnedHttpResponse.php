<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Contracts\Http;

final readonly class PinnedHttpResponse
{
    public function __construct(
        public int $status,
        public ?string $body,
    ) {}

    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
