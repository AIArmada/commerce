<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Data;

final readonly class FinalizationPhaseResult
{
    public function __construct(
        public bool $success,
        public ?string $error = null,
    ) {}

    public static function ok(): self
    {
        return new self(success: true);
    }

    public static function failed(string $error): self
    {
        return new self(success: false, error: $error);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'success' => $this->success,
            'error' => $this->error,
        ];
    }
}
