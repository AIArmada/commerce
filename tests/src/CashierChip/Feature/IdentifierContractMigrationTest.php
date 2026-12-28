<?php

declare(strict_types=1);

use AIArmada\CashierChip\Events\PaymentSucceeded;
use AIArmada\CashierChip\Features\Subscriptions\Actions\SyncChipPurchaseStatus;
use AIArmada\Chip\Data\PurchaseData;
use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;
use AIArmada\Commerce\Tests\CashierChip\Fixtures\User;
use AIArmada\Commerce\Tests\Support\PostgresTestDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

uses(CashierChipTestCase::class);

/**
 * @return array{connection: string, schema: string, previousConnection: string, previousDatabase: string, previousMorphKeyType: mixed}
 */
function cashierChipIdentifierConnection(string $morphKeyType): array
{
    $schema = 'cashier_chip_identifier_' . bin2hex(random_bytes(8));
    $connectionName = 'cashier_chip_identifier';
    $previousConnection = (string) DB::getDefaultConnection();
    $previousDatabase = (string) config('database.default');
    $previousMorphKeyType = config('commerce-support.database.morph_key_type');

    config()->set('commerce-support.database.morph_key_type', $morphKeyType);
    config()->set("database.connections.{$connectionName}", [
        ...PostgresTestDatabase::configuration(),
        'search_path' => $schema,
    ]);
    DB::purge($connectionName);
    $connection = DB::connection($connectionName);
    $connection->statement(sprintf('CREATE SCHEMA "%s"', $schema));
    DB::setDefaultConnection($connectionName);
    config()->set('database.default', $connectionName);

    return [
        'connection' => $connectionName,
        'schema' => $schema,
        'previousConnection' => $previousConnection,
        'previousDatabase' => $previousDatabase,
        'previousMorphKeyType' => $previousMorphKeyType,
    ];
}

/**
 * @param  array{connection: string, schema: string, previousConnection: string, previousDatabase: string, previousMorphKeyType: mixed}  $context
 */
function cashierChipIdentifierCleanup(array $context): void
{
    DB::setDefaultConnection($context['previousConnection']);
    config()->set('database.default', $context['previousDatabase']);
    config()->set('commerce-support.database.morph_key_type', $context['previousMorphKeyType']);
    DB::connection($context['connection'])->statement(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $context['schema']));
    DB::purge($context['connection']);
}

/**
 * @return list<string>
 */
function cashierChipIdentifierMigrations(): array
{
    $root = dirname(__DIR__, 4);

    return [
        $root . '/packages/cashier-chip/database/migrations/2001_12_01_000001_create_chip_subscriptions_table.php',
        $root . '/packages/cashier-chip/database/migrations/2001_12_01_000002_create_chip_subscription_items_table.php',
        $root . '/packages/cashier-chip/database/migrations/2001_12_01_000003_create_chip_payment_methods_table.php',
        $root . '/packages/cashier-chip/database/migrations/2001_12_01_000004_create_chip_renewal_attempts_table.php',
        $root . '/packages/chip/database/migrations/2000_07_01_000010_create_chip_customers_table.php',
    ];
}

/**
 * @param  array{connection: string, schema: string, previousConnection: string, previousDatabase: string, previousMorphKeyType: mixed}  $context
 * @return array<string, mixed>
 */
function cashierChipIdentifierColumn(array $context, string $table, string $column): array
{
    $row = DB::connection($context['connection'])->selectOne(
        'select data_type, character_maximum_length from information_schema.columns where table_schema = current_schema() and table_name = ? and column_name = ?',
        [$table, $column],
    );

    return is_object($row) ? (array) $row : [];
}

it('creates cashier-chip billable and chip customer subject morph keys from commerce-support morph key type', function (): void {
    $expected = [
        'uuid' => ['data_type' => 'uuid', 'length' => null],
        'ulid' => ['data_type' => 'character', 'length' => 26],
        'int' => ['data_type' => 'bigint', 'length' => null],
    ];

    foreach ($expected as $morphKeyType => $columnType) {
        $context = cashierChipIdentifierConnection($morphKeyType);

        try {
            foreach (cashierChipIdentifierMigrations() as $migrationPath) {
                (require $migrationPath)->up();
            }

            foreach ([
                ['cashier_chip_subscriptions', 'billable_id'],
                ['cashier_chip_payment_methods', 'billable_id'],
                ['cashier_chip_processed_purchases', 'billable_id'],
                ['chip_customers', 'subject_id'],
            ] as [$table, $column]) {
                $meta = cashierChipIdentifierColumn($context, $table, $column);

                expect($meta['data_type'] ?? null)->toBe($columnType['data_type'], "{$table}.{$column} for {$morphKeyType}")
                    ->and(($meta['character_maximum_length'] ?? null) !== null ? (int) $meta['character_maximum_length'] : null)
                    ->toBe($columnType['length'], "{$table}.{$column} length for {$morphKeyType}");
            }

            foreach ([
                'cashier_chip_subscriptions',
                'cashier_chip_subscription_items',
                'cashier_chip_payment_methods',
                'cashier_chip_renewal_attempts',
                'cashier_chip_processed_purchases',
                'chip_customers',
            ] as $table) {
                expect(cashierChipIdentifierColumn($context, $table, 'owner_id')['data_type'] ?? null)
                    ->toBe('uuid', "{$table}.owner_id for {$morphKeyType}");
            }
        } finally {
            cashierChipIdentifierCleanup($context);
        }
    }
});

it('replays the same purchase once for each supported billable key shape using the production migration', function (): void {
    $billableKeys = [
        'uuid' => (string) Str::uuid(),
        'ulid' => (string) Str::ulid(),
        'int' => 42,
    ];

    Event::fake([PaymentSucceeded::class]);

    foreach ($billableKeys as $morphKeyType => $billableKey) {
        $context = cashierChipIdentifierConnection($morphKeyType);

        try {
            foreach (cashierChipIdentifierMigrations() as $migrationPath) {
                (require $migrationPath)->up();
            }

            $billable = new class($billableKey) extends User
            {
                public function __construct(private mixed $billableKey)
                {
                    parent::__construct();
                }

                public function getKey(): mixed
                {
                    return $this->billableKey;
                }

                public function getMorphClass(): string
                {
                    return 'user';
                }
            };

            $purchaseId = 'pur_identifier_' . $morphKeyType . '_' . Str::lower(Str::random(8));
            $payload = [
                'id' => $purchaseId,
                'client_id' => 'cli_identifier_' . $morphKeyType,
                'status' => 'paid',
                'purchase' => [
                    'total' => 1000,
                    'currency' => 'MYR',
                ],
            ];
            $purchaseData = PurchaseData::from($payload);

            SyncChipPurchaseStatus::run($billable, $purchaseData, $payload);
            SyncChipPurchaseStatus::run($billable, $purchaseData, $payload);

            $row = DB::connection($context['connection'])
                ->table('cashier_chip_processed_purchases')
                ->where('purchase_id', $purchaseId)
                ->sole();

            expect((string) $row->billable_id)->toBe((string) $billableKey, "billable_id for {$morphKeyType}")
                ->and($row->event)->toBe('payment_succeeded')
                ->and(DB::connection($context['connection'])
                    ->table('cashier_chip_processed_purchases')
                    ->where('purchase_id', $purchaseId)
                    ->count())->toBe(1);
        } finally {
            cashierChipIdentifierCleanup($context);
        }
    }

    Event::assertDispatchedTimes(PaymentSucceeded::class, 3);
});
