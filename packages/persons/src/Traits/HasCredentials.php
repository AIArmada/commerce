<?php

declare(strict_types=1);

namespace AIArmada\Persons\Traits;

use AIArmada\Persons\Runtime\CredentialRelationModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

trait HasCredentials
{
    /**
     * @return MorphMany<Model, $this>
     */
    public function credentialAssignments(): MorphMany
    {
        return $this->morphMany(app(CredentialRelationModel::class)->assignment(), 'credentialable');
    }
}
