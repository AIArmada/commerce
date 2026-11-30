<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Features\Webhooks\Actions\ProcessWebhookCallAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use Spatie\WebhookClient\Models\WebhookCall;
use Tests\Support\EngineRace;

uses(TestCase::class);

/**
 * @param  array<string, mixed>  $payload
 */
function createWebhookRaceCall(array $payload): WebhookCall
{
    return WebhookCall::query()->create([
        'name' => 'owner-dedup-race',
        'url' => 'https://example.test/webhooks',
        'payload' => $payload,
    ]);
}

function runWebhookRaceCall(WebhookCall $call): bool
{
    $dispatched = false;

    (new ProcessWebhookCallAction)->handle(
        webhookCall: $call,
        extractEventType: static fn (array $payload): string => (string) $payload['event_type'],
        extractEventId: static fn (array $payload): ?string => (string) $payload['id'],
        processEvent: static function (string $eventType, array $payload) use (&$dispatched): void {
            $dispatched = true;
        },
        extractOwner: static fn (array $payload): array => [(string) $payload['__owner_type'], (string) $payload['__owner_id']],
    );

    return $dispatched;
}

it('atomically deduplicates concurrent PostgreSQL webhook claims and supersedes failed holders', function (): void {
    if (getenv('DB_CONNECTION') !== 'pgsql' || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('Run with DB_CONNECTION=pgsql and the pcntl extension.');
    }

    $schema = 'webhook_race_' . bin2hex(random_bytes(8));
    $previousDefault = DB::getDefaultConnection();

    config()->set('database.connections.webhook_race', [
        'driver' => 'pgsql',
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'port' => getenv('DB_PORT') ?: '5432',
        'database' => getenv('DB_DATABASE') ?: 'commerce_test',
        'username' => getenv('DB_USERNAME') ?: 'postgres',
        'password' => getenv('DB_PASSWORD') ?: '',
        'search_path' => 'public',
    ]);

    DB::connection('webhook_race')->statement("CREATE SCHEMA {$schema}");

    try {
        config()->set('database.connections.webhook_race.search_path', $schema);
        DB::purge('webhook_race');
        DB::setDefaultConnection('webhook_race');
        Schema::clearResolvedInstance('db.schema');

        (require dirname(__DIR__, 3) . '/packages/commerce-support/database/migrations/1970_01_01_000004_create_webhook_calls_table.php.stub')->up();

        foreach ([null, 'failed', 'processing'] as $holderStatus) {
            $payload = [
                'event_type' => 'payment.completed',
                'id' => 'evt_' . ($holderStatus ?? 'fresh') . '_race',
                '__owner_type' => 'team',
                '__owner_id' => 'owner-one',
            ];

            $failed = null;

            if ($holderStatus !== null) {
                $failed = createWebhookRaceCall($payload);
                $failed->forceFill([
                    'status' => $holderStatus,
                    'updated_at' => now()->subMinutes(31),
                    'event_type' => $payload['event_type'],
                    'event_id' => $payload['id'],
                    'owner_type' => 'team',
                    'owner_id' => 'owner-one',
                    'owner_hash' => ProcessWebhookCallAction::ownerHashFor(['team', 'owner-one']),
                    'failed_at' => now(),
                ])->save();
            }

            $first = createWebhookRaceCall($payload);
            $second = createWebhookRaceCall($payload);
            $other = createWebhookRaceCall(array_replace($payload, ['__owner_id' => 'owner-two']));

            $results = EngineRace::run([
                'first' => static fn (): bool => runWebhookRaceCall(WebhookCall::query()->findOrFail($first->getKey())),
                'second' => static fn (): bool => runWebhookRaceCall(WebhookCall::query()->findOrFail($second->getKey())),
                'other' => static fn (): bool => runWebhookRaceCall(WebhookCall::query()->findOrFail($other->getKey())),
            ]);

            expect($results['first'])->not->toBe($results['second'])
                ->and($results['other'])->toBeTrue()
                ->and($first->fresh()?->status)->toBe('processed')
                ->and($second->fresh()?->status)->toBe('processed')
                ->and($other->fresh()?->status)->toBe('processed')
                ->and(WebhookCall::query()->where('event_id', $payload['id'])->count())->toBe(2);

            if ($failed !== null) {
                expect($failed->fresh()?->status)->toBe('superseded')
                    ->and(runWebhookRaceCall($failed))->toBeFalse();
            }
        }
    } finally {
        DB::connection('webhook_race')->statement("DROP SCHEMA IF EXISTS {$schema} CASCADE");
        DB::setDefaultConnection($previousDefault);
        Schema::clearResolvedInstance('db.schema');
        DB::purge('webhook_race');
    }
});
