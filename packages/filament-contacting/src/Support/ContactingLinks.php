<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Support;

use AIArmada\CommerceSupport\Support\AbsoluteHttpUrl;

final class ContactingLinks
{
    public static function safeHttpUrl(?string $url): ?string
    {
        return AbsoluteHttpUrl::normalize($url);
    }
}
