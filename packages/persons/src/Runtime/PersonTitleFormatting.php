<?php

declare(strict_types=1);

namespace AIArmada\Persons\Runtime;

use AIArmada\Persons\Models\Person;

interface PersonTitleFormatting
{
    public function format(Person $person): string;
}
