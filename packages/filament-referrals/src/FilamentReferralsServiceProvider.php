<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferrals;

use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\FilamentReferrals\Policies\ReferralInvitePolicy;
use AIArmada\FilamentReferrals\Policies\ReferralProgramPolicy;
use AIArmada\FilamentReferrals\Policies\ReferralRewardPolicy;
use AIArmada\Referrals\Models\ReferralInvite;
use AIArmada\Referrals\Models\ReferralProgram;
use AIArmada\Referrals\Models\ReferralReward;
use Illuminate\Support\Facades\Gate;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class FilamentReferralsServiceProvider extends PackageServiceProvider
{
    public static string $name = 'filament-referrals';

    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasConfigFile();
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(FilamentReferralsPlugin::class);
    }

    public function packageBooted(): void
    {
        Gate::policy(ReferralProgram::class, ReferralProgramPolicy::class);
        Gate::policy(ReferralInvite::class, ReferralInvitePolicy::class);
        Gate::policy(ReferralReward::class, ReferralRewardPolicy::class);

        if ($this->app->bound(PermissionCatalog::class)) {
            $catalog = app(PermissionCatalog::class);
            $catalog->registerModelActions(ReferralProgram::class, ['viewAny', 'view', 'create', 'update', 'delete', 'restore', 'forceDelete']);
            $catalog->registerModelActions(ReferralInvite::class, ['viewAny', 'view', 'update', 'delete']);
            $catalog->registerModelActions(ReferralReward::class, ['viewAny', 'view', 'update', 'delete']);
        }
    }
}
