<?php

declare(strict_types=1);

namespace AIArmada\Communications\Data;

final readonly class CommunicationDefinitionData
{
    /**
     * @param  array<string>  $channels
     * @param  array<string|int>  $recipientIds
     * @param  array<string, mixed>  $content
     */
    public function __construct(
        public string $notifiableClass,
        public string $notificationClass,
        public array $channels = [],
        public array $recipientIds = [],
        public array $content = [],
        public ?string $locale = null,
        public ?string $timezone = null,
    ) {}
}
