<?php

declare(strict_types=1);

namespace AIArmada\Persons\Traits;

use AIArmada\Persons\Runtime\TitleRelationModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

trait HasTitles
{
    /**
     * @return MorphMany<Model, $this>
     */
    public function titleAssignments(): MorphMany
    {
        return $this->morphMany(app(TitleRelationModel::class)->assignment(), 'titleable');
    }
}
