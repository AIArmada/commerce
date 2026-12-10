<?php

declare(strict_types=1);

namespace AIArmada\FilamentJnt\Support;

use Illuminate\Database\Eloquent\Model;

final class RecordAttributes
{
    /** @return array<string, mixed> */
    public static function from(mixed $record): array
    {
        if ($record instanceof Model) {
            return $record->getAttributes();
        }

        if (is_array($record)) {
            return $record;
        }

        return [];
    }
}
