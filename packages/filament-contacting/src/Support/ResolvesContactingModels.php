<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Support;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Contacting\Features\ContactMethods\Api\ContactMethodsApi;
use AIArmada\Contacting\Features\Snapshots\Api\SnapshotsApi;
use AIArmada\Contacting\Features\SocialProfiles\Api\SocialProfilesApi;

final class ResolvesContactingModels
{
    public function contactMethod(): string
    {
        return ModelClassGuard::assertModelClass(app(ContactMethodsApi::class)->contactMethodModelClass()());
    }

    public function socialProfile(): string
    {
        return ModelClassGuard::assertModelClass(app(SocialProfilesApi::class)->socialProfileModelClass()());
    }

    public function contactSnapshot(): string
    {
        return ModelClassGuard::assertModelClass(app(SnapshotsApi::class)->contactSnapshotModelClass()());
    }
}
