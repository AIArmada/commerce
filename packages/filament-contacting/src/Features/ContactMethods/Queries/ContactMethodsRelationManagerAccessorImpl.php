<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Features\ContactMethods\Queries;

use AIArmada\FilamentContacting\Features\ContactMethods\Api\ContactMethodsRelationManagerAccessor;
use AIArmada\FilamentContacting\Features\ContactMethods\EntryPoints\Filament\RelationManagers\ContactMethodsRelationManager;

final class ContactMethodsRelationManagerAccessorImpl implements ContactMethodsRelationManagerAccessor
{
    public function contactMethodsRelationManagerClass(): string
    {
        return ContactMethodsRelationManager::class;
    }
}
