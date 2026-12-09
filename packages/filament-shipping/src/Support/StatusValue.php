<?php

declare(strict_types=1);

namespace AIArmada\FilamentShipping\Support;

use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use Spatie\ModelStates\State;

final class StatusValue
{
    public static function from(mixed $state): string
    {
        if (is_string($state)) {
            return $state;
        }

        if ($state instanceof BackedEnum) {
            return (string) $state->value;
        }

        if ($state instanceof State) {
            return $state->getValue();
        }

        return '';
    }

    public static function fromRecord(Model $record): string
    {
        return self::from($record->getAttribute('status'));
    }
}
