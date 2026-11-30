<?php

declare(strict_types=1);

namespace AIArmada\Communications\Contracts;

use AIArmada\Communications\Data\RenderedContentData;

interface ContentRenderer
{
    /** @param array<string, mixed> $variables */
    public function render(
        string $templateId,
        string $channel,
        ?string $locale,
        array $variables,
    ): RenderedContentData;

    public function renderFromNotification(
        mixed $notifiable,
        mixed $notification,
        string $channel,
    ): RenderedContentData;
}
