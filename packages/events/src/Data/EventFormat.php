<?php

declare(strict_types=1);

namespace AIArmada\Events\Data;

use AIArmada\CommerceSupport\Traits\HasLabelOptions;

enum EventFormat: string
{
    use HasLabelOptions;

    case InPerson = 'in_person';
    case Online = 'online';
    case Hybrid = 'hybrid';

    public function label(): string
    {
        return match ($this) {
            self::InPerson => 'In Person',
            self::Online => 'Online',
            self::Hybrid => 'Hybrid',
        };
    }
}
