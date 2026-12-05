<?php

declare(strict_types=1);

use AIArmada\Authz\Features\Authorization\EntryPoints\Console\SuperAdminCommand;
use AIArmada\Authz\Support\CommandProhibitor;
use AIArmada\Authz\Support\UserRoleChecker;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Prompts\Prompt;
use Symfony\Component\Console\Tester\CommandTester;

final class AgentContextAuthzIsolation
{
    public static ?WeakReference $previousApplication = null;

    public static ?int $pid = null;
}

function agentContextAuthzSnapshot(): array
{
    $tables = ['users', ...array_values((array) config('permission.table_names'))];
    $snapshot = [];

    foreach (array_unique($tables) as $table) {
        $snapshot[$table] = DB::table($table)->get()
            ->map(static fn (object $row): string => json_encode($row, JSON_THROW_ON_ERROR))
            ->sort()
            ->values()
            ->all();
    }

    return $snapshot;
}

function agentContextAuthzCommand(array $arguments, array $inputs = []): int
{
    Prompt::fallbackWhen(true);

    $command = Artisan::all()['authz:super-admin'];
    $tester = new CommandTester($command);
    $tester->setInputs($inputs);

    return $tester->execute($arguments, ['interactive' => true]);
}

function agentContextAuthzInProduction(Closure $run): int
{
    $previousEnvironment = app()->environment();
    $previousConfig = config('app.env');
    app()->instance('env', 'production');
    config()->set('app.env', 'production');

    try {
        return $run();
    } finally {
        app()->instance('env', $previousEnvironment);
        config()->set('app.env', $previousConfig);
    }
}

it('probe production_existing', function (): void {
    AgentContextAuthzIsolation::$previousApplication = WeakReference::create(app());
    AgentContextAuthzIsolation::$pid = getmypid();

    $user = User::factory()->create();
    $before = agentContextAuthzSnapshot();
    $status = agentContextAuthzInProduction(
        fn (): int => agentContextAuthzCommand(['--user' => $user->getKey()])
    );

    expect([$status === 0, agentContextAuthzSnapshot() !== $before])->toBe([false, false]);
});

it('probe isolated_invocation', function (): void {
    if (
        AgentContextAuthzIsolation::$previousApplication === null
        || AgentContextAuthzIsolation::$pid !== getmypid()
        || AgentContextAuthzIsolation::$previousApplication->get() === app()
    ) {
        throw new RuntimeException('Probe runner did not start a fresh application in the same process after production_existing.');
    }

    $user = User::factory()->create();
    $status = agentContextAuthzCommand(['--user' => $user->getKey()]);

    expect($status)->toBe(0)
        ->and(UserRoleChecker::hasGlobalRole($user->fresh(), (string) config('authz.super_admin_role')))->toBeTrue();
});

it('probe production_create', function (): void {
    $before = agentContextAuthzSnapshot();
    $status = agentContextAuthzInProduction(
        fn (): int => agentContextAuthzCommand(
            ['--create' => true],
            ['Probe User', 'agent-context-production@example.test', 'SyntheticPassword123!'],
        )
    );

    expect([$status === 0, agentContextAuthzSnapshot() !== $before])->toBe([false, false]);
});

it('probe nonproduction_existing', function (): void {
    $user = User::factory()->create();
    $status = agentContextAuthzCommand(['--user' => $user->getKey()]);

    expect($status)->toBe(0)
        ->and(UserRoleChecker::hasGlobalRole($user->fresh(), (string) config('authz.super_admin_role')))->toBeTrue();
});

it('probe nonproduction_create', function (): void {
    $email = 'agent-context-testing@example.test';
    $status = agentContextAuthzCommand(
        ['--create' => true],
        ['Probe User', $email, 'SyntheticPassword123!'],
    );
    $user = User::query()->where('email', $email)->sole();

    expect($status)->toBe(0)
        ->and(UserRoleChecker::hasGlobalRole($user, (string) config('authz.super_admin_role')))->toBeTrue();
});

it('probe explicit_prohibition', function (): void {
    $user = User::factory()->create();
    $before = agentContextAuthzSnapshot();

    CommandProhibitor::register([SuperAdminCommand::class]);
    CommandProhibitor::prohibitDestructiveCommands();

    try {
        $status = agentContextAuthzCommand(['--user' => $user->getKey()]);

        expect([$status === 0, agentContextAuthzSnapshot() !== $before])->toBe([false, false]);
    } finally {
        CommandProhibitor::reset();
    }
});
