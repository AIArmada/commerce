<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\RecipientRouting\Data;

final readonly class RecipientPreferenceWrite
{
    public function __construct(
        public RecipientPreferenceKey $key,
        public RecipientPreferenceData $data,
    ) {}
}
