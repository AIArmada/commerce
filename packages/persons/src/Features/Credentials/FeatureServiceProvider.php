<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Credentials;

use AIArmada\Persons\Features\Credentials\Actions\AssignCredentialAction;
use AIArmada\Persons\Features\Credentials\Actions\DeletePersonCredentials;
use AIArmada\Persons\Features\Credentials\Api\PersonCredentialsCleaner;
use AIArmada\Persons\Features\Credentials\Queries\CredentialRelationModelResolver;
use AIArmada\Persons\Runtime\CredentialRelationModel;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(CredentialRelationModel::class, CredentialRelationModelResolver::class);
        $app->bind(PersonCredentialsCleaner::class, DeletePersonCredentials::class);
        $app->bind(AssignCredentialAction::class);
    }
}
