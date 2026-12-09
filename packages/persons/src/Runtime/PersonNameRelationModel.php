<?php

declare(strict_types=1);

namespace AIArmada\Persons\Runtime;

use Illuminate\Database\Eloquent\Model;

interface PersonNameRelationModel
{
    /** @return class-string<Model> */
    public function name(): string;
}
