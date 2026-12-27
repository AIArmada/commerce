<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Platform;

use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class SlugAutofill
{
    public static function onCreate(Set $set, ?string $state, mixed $record): void
    {
        if (! $record instanceof Model) {
            $set('slug', $state ? Str::slug($state) : '');
        }
    }
}
