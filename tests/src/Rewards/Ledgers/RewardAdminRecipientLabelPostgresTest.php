<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentRewards\Support\RewardAdminLookupCache;
use AIArmada\Rewards\Features\Finance\Models\RewardPayee;
use AIArmada\Rewards\Tests\Ledgers\Support\RewardLedgerWorkerDb;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $config = RewardLedgerWorkerDb::connectionConfig();
    $socket = @fsockopen((string) $config['host'], (int) $config['port'], $errno, $errstr, 2);

    if ($socket === false) {
        $this->markTestSkipped('Isolated PostgreSQL fixture at 127.0.0.1:45432 is unavailable.');
    }

    fclose($socket);
});

it('resolves a varchar recipient id against a PostgreSQL uuid recipient key', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('labelpg');

    try {
        config()->set('rewards.owner.enabled', false);

        $connection = DB::connection();
        Schema::connection($connection->getName())->create('label_recipients', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('email')->nullable();
            $table->string('name')->nullable();
        });

        Relation::morphMap(['label_member' => PgLabelRecipient::class], false);

        $recipientId = (string) Str::uuid();
        $connection->table('label_recipients')->insert([
            'id' => $recipientId,
            'email' => 'postgres-recipient@example.test',
            'name' => 'Postgres Recipient',
        ]);

        $payee = RewardPayee::query()->create([
            'recipient_type' => 'label_member',
            'recipient_id' => $recipientId,
            'method' => 'manual',
            'account_ref' => 'pg-account',
            'account_display' => 'Postgres account',
            'status' => 'pending',
        ]);

        $cache = app(RewardAdminLookupCache::class);

        [$queries, $label] = OwnerContext::withOwner(null, function () use ($cache, $payee, $recipientId): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $cache->preloadRecipients([$payee]);
            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            return [$queries, $cache->recipientLabel('label_member', $recipientId)];
        });

        expect($queries)->toHaveCount(1)
            ->and($label)->toBe('postgres-recipient@example.test');
    } finally {
        Relation::morphMap([], false);
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

final class PgLabelRecipient extends Model
{
    public $incrementing = false;

    protected $table = 'label_recipients';

    protected $keyType = 'string';

    protected $guarded = [];
}
