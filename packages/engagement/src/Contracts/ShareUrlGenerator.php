<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Contracts;

interface ShareUrlGenerator
{
    /** @param array<string, mixed> $options */
    public function generateShareUrl(mixed $shareable, array $options = []): string;
}
