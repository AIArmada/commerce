<?php

declare(strict_types=1);

namespace AIArmada\Persons\Runtime;

use Illuminate\Database\Eloquent\Model;

/**
 * Internal Eloquent relationship composition, not a cross-feature domain API.
 * The owning feature supplies the related model classes.
 */
interface TitleRelationModel
{
    /** @return class-string<Model> */
    public function assignment(): string;
}
