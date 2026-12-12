<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\Actions\Importer\Concerns;

use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

/**
 * Enforces registered Laravel policies for create-only import rows.
 */
trait AuthorizesImportedRecords
{
    protected function authorizeRecordCreate(): void
    {
        $modelClass = static::getModel();

        $user = $this->resolveImportUser();

        if ($user === null) {
            throw new RowImportFailedException('You are not authorized to create this record.');
        }

        if (Gate::getPolicyFor($modelClass) === null) {
            return;
        }

        if (! Gate::forUser($user)->allows('create', $modelClass)) {
            throw new RowImportFailedException('You are not authorized to create this record.');
        }
    }

    protected function resolveImportUser(): ?Authenticatable
    {
        if ($this->import->getAttribute('user_id') === null) {
            return null;
        }

        $user = $this->import->getRelationValue('user');

        return $user instanceof Authenticatable ? $user : null;
    }
}
