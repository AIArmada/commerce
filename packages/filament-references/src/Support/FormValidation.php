<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferences\Support;

use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;

final class FormValidation
{
    public static function forData(ValidationException $exception): ValidationException
    {
        $errors = [];
        foreach ($exception->errors() as $field => $messages) {
            $errors[str_starts_with($field, 'data.') ? $field : 'data.' . $field] = $messages;
        }

        Notification::make()->title('Reference not saved')->body($exception->getMessage())->danger()->send();

        return ValidationException::withMessages($errors);
    }
}
