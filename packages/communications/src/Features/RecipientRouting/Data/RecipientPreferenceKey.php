<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\RecipientRouting\Data;

use InvalidArgumentException;

final readonly class RecipientPreferenceKey
{
    public function __construct(
        public ?string $channel = null,
        public ?string $category = null,
        public ?string $scopeType = null,
        public ?string $scopeKey = null,
    ) {
        if (($scopeType === null) !== ($scopeKey === null)) {
            throw new InvalidArgumentException('Scope type and key must both be present or both be null.');
        }

        foreach ([$channel, $category, $scopeType, $scopeKey] as $value) {
            if ($value !== null && mb_trim($value) === '') {
                throw new InvalidArgumentException('Preference key values must not be empty.');
            }
        }
    }

    /** @return array<string, string|null> */
    public function attributes(): array
    {
        return [
            'channel' => $this->channel,
            'category' => $this->category,
            'scope_type' => $this->scopeType,
            'scope_key' => $this->scopeKey,
        ];
    }
}
