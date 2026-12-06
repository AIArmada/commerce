<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\PostgresTestDatabase;
use AIArmada\Membership\Actions\AcceptInvitationAction;
use AIArmada\Membership\Actions\AddMemberAction;
use AIArmada\Membership\Actions\ApplyForMembershipAction;
use AIArmada\Membership\Actions\InviteMemberAction;
use AIArmada\Membership\Actions\TransferOwnershipAction;
use AIArmada\Membership\Enums\InvitationStatus;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Exceptions\InvalidInvitationException;
use AIArmada\Membership\Exceptions\PendingApplicationConflictException;
use AIArmada\Membership\Exceptions\PendingInvitationConflictException;
use AIArmada\Membership\Models\MembershipApplication;
use AIArmada\Membership\Models\MembershipInvitation;
use AIArmada\Membership\Tests\Fixtures\TestSubject;
use AIArmada\Membership\Tests\MembershipTestCase;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(MembershipTestCase::class);

beforeEach(function (): void {
    $this->originalConnection = DB::getDefaultConnection();
    $this->raceConfiguration = PostgresTestDatabase::isolatedConfiguration();

    config([
        'database.connections.membership_first' => $this->raceConfiguration,
        'database.connections.membership_second' => $this->raceConfiguration,
        'membership.owner.enabled' => false,
        'authz.scopes.enabled' => false,
    ]);

    $first = DB::connection('membership_first');
    $second = DB::connection('membership_second');
    $first->setTransactionManager(new DatabaseTransactionsManager);
    $second->setTransactionManager(new DatabaseTransactionsManager);
    $second->statement("SET lock_timeout = '1s'");

    DB::setDefaultConnection('membership_first');
    Schema::clearResolvedInstance('db.schema');

    foreach (['membership', 'authz'] as $package) {
        expect(Artisan::call('migrate', [
            '--database' => 'membership_first',
            '--path' => dirname(__DIR__, 3) . "/packages/{$package}/database/migrations",
            '--realpath' => true,
            '--force' => true,
        ]))->toBe(0);
    }

    $schema = $first->getSchemaBuilder();
    $schema->create('users', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('password');
        $table->timestampTz('email_verified_at')->nullable();
        $table->timestampsTz();
    });

    $schema->create('test_subjects', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('name');
        $table->timestampsTz();
    });

    $schema->create('test_subject_members', function (Blueprint $table): void {
        $table->foreignUuid('test_subject_id');
        $table->foreignUuid('user_id');
        $table->string('role')->nullable();
        $table->timestampTz('joined_at')->nullable();
        $table->timestampsTz();
        $table->primary(['test_subject_id', 'user_id']);
    });

    expect($first->selectOne('SELECT pg_backend_pid() AS pid')->pid)
        ->not->toBe($second->selectOne('SELECT pg_backend_pid() AS pid')->pid);

    $this->subjectId = (string) TestSubject::query()->create(['name' => 'Race subject'])->getKey();
    $inviter = User::query()->create(['name' => 'Inviter', 'email' => 'inviter@example.com', 'password' => 'secret']);
    $user = User::query()->create(['name' => 'Applicant', 'email' => 'applicant@example.com', 'password' => 'secret']);
    $user->forceFill(['email_verified_at' => now()])->save();
    $this->inviterId = (string) $inviter->getKey();
    $this->userId = (string) $user->getKey();
});

afterEach(function (): void {
    DB::setDefaultConnection($this->originalConnection);
    Schema::clearResolvedInstance('db.schema');
    DB::purge('membership_second');
    DB::purge('membership_first');
});

it('serializes competing invitation and application requests in both orders', function (bool $inviteFirst): void {
    $invite = fn () => InviteMemberAction::run(
        TestSubject::query()->findOrFail($this->subjectId),
        'applicant@example.com',
        MemberRole::Viewer,
        User::query()->findOrFail($this->inviterId),
    );

    $apply = fn () => ApplyForMembershipAction::run(
        TestSubject::query()->findOrFail($this->subjectId),
        User::query()->findOrFail($this->userId),
        'Application',
    );

    $winner = $inviteFirst ? $invite : $apply;
    $loser = $inviteFirst ? $apply : $invite;

    DB::connection('membership_first')->transaction(function () use ($winner, $loser): void {
        $winner();
        DB::setDefaultConnection('membership_second');

        try {
            expect($loser)->toThrow(QueryException::class, '55P03');
        } finally {
            DB::setDefaultConnection('membership_first');
        }
    });

    DB::setDefaultConnection('membership_second');

    expect($loser)->toThrow($inviteFirst ? PendingInvitationConflictException::class : PendingApplicationConflictException::class)
        ->and(MembershipInvitation::query()->count())->toBe($inviteFirst ? 1 : 0)
        ->and(MembershipApplication::query()->count())->toBe($inviteFirst ? 0 : 1);
})->with([true, false]);

it('checks invitee verification under a separate connection row lock', function (): void {
    $invite = $this->createInvitation([
        'subject_type' => TestSubject::query()->findOrFail($this->subjectId)->getMorphClass(),
        'subject_id' => $this->subjectId,
        'recipient' => 'applicant@example.com',
        'role' => MemberRole::Viewer->spatieRoleName(),
        'invited_by' => $this->inviterId,
        'expires_at' => now()->addDay(),
    ], 'known-token');

    $accept = fn () => AcceptInvitationAction::run(
        MembershipInvitation::query()->findOrFail($invite->getKey()),
        User::query()->findOrFail($this->userId),
        'known-token',
    );

    DB::connection('membership_first')->transaction(function () use ($accept): void {
        User::query()->whereKey($this->userId)->update(['email_verified_at' => null]);
        DB::setDefaultConnection('membership_second');

        try {
            expect($accept)->toThrow(QueryException::class, '55P03');
        } finally {
            DB::setDefaultConnection('membership_first');
        }
    });

    DB::setDefaultConnection('membership_second');

    expect($accept)->toThrow(InvalidInvitationException::class, 'Invitation recipient identity could not be verified.')
        ->and(MembershipInvitation::query()->findOrFail($invite->getKey())->status)->toBe(InvitationStatus::Pending);
});

it('rejects a stale ownership transfer after a concurrent transfer commits', function (): void {
    $subject = TestSubject::query()->findOrFail($this->subjectId);
    $owner = User::query()->findOrFail($this->inviterId);
    $target = User::query()->findOrFail($this->userId);

    AddMemberAction::make()->bootstrapOwner($subject, $owner);
    AddMemberAction::run($subject, $target, MemberRole::Viewer);

    $transfer = fn () => TransferOwnershipAction::run(
        TestSubject::query()->findOrFail($this->subjectId),
        User::query()->findOrFail($this->inviterId),
        User::query()->findOrFail($this->userId),
    );

    DB::connection('membership_first')->transaction(function () use ($transfer): void {
        $transfer();
        DB::setDefaultConnection('membership_second');

        try {
            expect($transfer)->toThrow(QueryException::class, '55P03');
        } finally {
            DB::setDefaultConnection('membership_first');
        }
    });

    DB::setDefaultConnection('membership_second');

    expect($transfer)->toThrow(AuthorizationException::class)
        ->and(TestSubject::query()->findOrFail($this->subjectId)->members()->wherePivot('role', MemberRole::Owner->spatieRoleName())->sole()->getKey())
        ->toBe($this->userId);
});

it('enforces the actual migration partial index independently of the action', function (): void {
    $attributes = [
        'subject_type' => TestSubject::query()->findOrFail($this->subjectId)->getMorphClass(),
        'subject_id' => $this->subjectId,
        'recipient' => 'applicant@example.com',
        'role' => MemberRole::Viewer->spatieRoleName(),
        'invited_by' => $this->inviterId,
    ];

    $invite = $this->createInvitation($attributes);

    DB::setDefaultConnection('membership_second');

    expect(fn () => $this->createInvitation([...$attributes, 'role' => MemberRole::Admin->spatieRoleName()]))
        ->toThrow(UniqueConstraintViolationException::class);

    DB::setDefaultConnection('membership_first');
    $invite->transitionStatusTo(InvitationStatus::Revoked, User::query()->findOrFail($this->inviterId))->save();

    DB::setDefaultConnection('membership_second');
    expect($this->createInvitation($attributes)->status)->toBe(InvitationStatus::Pending);
});


it('serializes adding membership against deletion of the member account in both orders', function (bool $addFirst): void {
    $stale = User::query()->findOrFail($this->userId);
    $add = function () use ($stale): void {
        $user = (clone $stale)->setConnection(DB::getDefaultConnection());
        AddMemberAction::run(TestSubject::query()->findOrFail($this->subjectId), $user, MemberRole::Viewer);
    };
    $delete = function (): void {
        DB::transaction(function (): void {
            DB::table('users')->where('id', $this->userId)->lockForUpdate()->first();
            DB::table('test_subject_members')->where('user_id', $this->userId)->delete();
            DB::table('users')->where('id', $this->userId)->delete();
        });
    };

    DB::connection('membership_first')->transaction(function () use ($add, $delete, $addFirst): void {
        ($addFirst ? $add : $delete)();
        DB::setDefaultConnection('membership_second');

        try {
            expect($addFirst ? $delete : $add)->toThrow(QueryException::class, '55P03');
        } finally {
            DB::setDefaultConnection('membership_first');
        }
    });

    DB::setDefaultConnection('membership_second');

    if ($addFirst) {
        $delete();
    } else {
        expect($add)->toThrow(ModelNotFoundException::class);
    }

    expect(DB::table('test_subject_members')->where('user_id', $this->userId)->count())->toBe(0)
        ->and(DB::table('users')->where('id', $this->userId)->count())->toBe(0);
})->with([true, false]);
