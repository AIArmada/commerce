<?php

declare(strict_types=1);

namespace Tests\src\Referrals;

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\TestCase as BaseTestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Referrals\Actions\AcceptReferralInvite;
use AIArmada\Referrals\Actions\CreateReferralInvite;
use AIArmada\Referrals\Actions\CreateReferralProgram;
use AIArmada\Referrals\Actions\Results\ReferralInviteCreationResult;
use AIArmada\Referrals\Contracts\VerifiedReferralContactReader;
use AIArmada\Referrals\Models\ReferralInvite;
use AIArmada\Referrals\Models\ReferralProgram;
use AIArmada\Referrals\ReferralsServiceProvider;
use Composer\Autoload\ClassLoader;
use Illuminate\Database\Eloquent\Model;

$projectRoot = dirname(__DIR__, 3);
/** @var ClassLoader $composerLoader */
$composerLoader = require $projectRoot . '/vendor/autoload.php';
$composerLoader->addPsr4('AIArmada\\Referrals\\', $projectRoot . '/packages/referrals/src');
$composerLoader->addPsr4('AIArmada\\Referrals\\Database\\Factories\\', $projectRoot . '/packages/referrals/database/factories');

abstract class ReferralsTestCase extends BaseTestCase
{
    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders(mixed $app): array
    {
        return [...parent::getPackageProviders($app), ReferralsServiceProvider::class];
    }

    protected function newOwner(): User
    {
        return User::factory()->create();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function newProgram(User $owner, array $overrides = []): ReferralProgram
    {
        $attributes = array_replace([
            'name' => 'Member referral',
            'slug' => 'member-referral-' . bin2hex(random_bytes(4)),
            'status' => 'active',
            'qualifier_outcome' => 'first_registration',
            'currency' => 'MYR',
            'referrer_reward' => ['driver' => 'manual'],
            'referee_reward' => ['driver' => 'manual'],
        ], $overrides);

        return OwnerContext::withOwner(
            $owner,
            fn (): ReferralProgram => CreateReferralProgram::run($attributes),
        );
    }

    protected function newInvite(
        User $owner,
        ReferralProgram $program,
        User $referrer,
        string $inviteeContact,
        ?string $referrerContact = null,
    ): ReferralInviteCreationResult {
        return OwnerContext::withOwner(
            $owner,
            fn (): ReferralInviteCreationResult => CreateReferralInvite::run(
                $program,
                $referrer,
                $inviteeContact,
                $referrerContact,
            ),
        );
    }

    protected function acceptInvite(User $owner, string $token, User $invitee, string $contact): ReferralInvite
    {
        return OwnerContext::withOwner(
            $owner,
            fn (): ReferralInvite => AcceptReferralInvite::run($token, $invitee, $contact),
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->bind(VerifiedReferralContactReader::class, static fn (): VerifiedReferralContactReader => new class implements VerifiedReferralContactReader
        {
            public function contacts(string $actorType, string $actorId): array
            {
                if ($actorType !== (new User)->getMorphClass()) {
                    return [];
                }

                $user = User::query()->whereKey($actorId)->firstOrFail();

                return $user->getAttribute('email_verified_at') !== null ? [$user->email] : [];
            }
        });

        request()->attributes->remove(OwnerContext::REQUEST_KEY);
        Model::clearBootedModels();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('referrals.owner', [
            'enabled' => true,
            'include_global' => false,
            'auto_assign_on_create' => true,
            'owner_type_column' => 'owner_type',
            'owner_id_column' => 'owner_id',
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/referrals/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations/fixtures/referrals');
    }
}
