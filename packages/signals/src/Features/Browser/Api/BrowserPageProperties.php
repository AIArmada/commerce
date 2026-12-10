<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Browser\Api;

interface BrowserPageProperties
{
    public function add(BrowserPagePropertyContributor $contributor): void;

    /** @return array<string, mixed> */
    public function currentPageProperties(): array;
}
