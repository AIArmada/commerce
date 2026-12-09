<?php

declare(strict_types=1);

namespace AIArmada\Docs\Support;

use AIArmada\Docs\Data\DocType;

final class DocTypeKey
{
    public static function sanitize(?string $docType): ?string
    {
        if ($docType === null || $docType === '') {
            return null;
        }

        if (DocType::tryFrom($docType) !== null) {
            return $docType;
        }

        if (preg_match('/^[A-Za-z0-9_-]+$/', $docType) === 1) {
            return $docType;
        }

        return null;
    }
}
