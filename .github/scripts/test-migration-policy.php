<?php

declare(strict_types=1);

require __DIR__ . '/check-migration-policy.php';

$package = 'packages/cart/database/migrations/create_cart.php';
$demo = 'demo/database/migrations/create_users.php';
$cases = [
    [$package, '<?php $table->json("a");', ['migration.jsonb:1']],
    [$package, "<?php\n\$table->\n /* comment */ JSON ('a');", ['migration.jsonb:3']],
    [$package, '<?php $table->jsonb("a")->nullable();', []],
    [$package, '<?php $table?->json("a");', ['migration.jsonb:1']],
    [$package, '<?php $table->jsonSerialize(); json_encode([]);', []],
    [$package, '<?php // $table->json("a");', []],
    [$package, '<?php $text = \'$table->json("a");\';', []],
    [$package, "<?php\n\$table->json('a');\n\$table->json('b');", ['migration.jsonb:2', 'migration.jsonb:3']],
    [$package, '<?php $table->foreignUuid("owner_id")->nullable();', []],
    [$package, '<?php $table->foreignUuid("owner_id")->constrained()->cascadeOnDelete();', ['migration.foreign-key:1', 'migration.foreign-key:1']],
    [$package, '<?php $table->foreign("owner_id")->references("id")->on("owners");', ['migration.foreign-key:1']],
    [$package, '<?php $table->foreignUuid("owner_id")->nullOnDelete();', ['migration.foreign-key:1']],
    [$package, '<?php $table->softDeletesTz();', ['migration.soft-delete:1']],
    [$package, '<?php $table->timestampTz("deleted_at")->nullable();', ['migration.soft-delete:1']],
    ['packages/chip/database/migrations/2000_07_01_000004_create_chip_bank_accounts_table.php', '<?php $table->timestampTz("deleted_at")->nullable();', []],
    ['packages/chip/database/migrations/2000_07_01_000004_create_chip_bank_accounts_table.php', '<?php $table->softDeletesTz();', ['migration.soft-delete:1']],
    ['packages/chip/database/migrations/2000_07_01_000004_create_chip_bank_accounts_table.php', '<?php $table->string("deleted_at");', ['migration.soft-delete:1']],
    ['packages/chip/database/migrations/2000_07_01_000004_create_chip_bank_accounts_table.php', '<?php $table->json("payload");', ['migration.jsonb:1']],
    ['packages/chip/database/migrations/another_table.php', '<?php $table->timestampTz("deleted_at")->nullable();', ['migration.soft-delete:1']],
    [$package, '<?php $table->timestampTz("archived_at")->nullable();', []],
    [$package, '<?php $table->string("deleted_at_reason");', []],
    [$demo, '<?php $table->foreignId("user_id")->constrained(); $table->softDeletes();', []],
    [$demo, '<?php $table->json("settings");', ['migration.jsonb:1']],
    [$package, '<?php DB::statement("ALTER TABLE lines ADD CONSTRAINT lines_order_fk FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE");', ['migration.foreign-key:1']],
    [$package, '<?php DB::unprepared("CREATE TABLE lines (order_id uuid REFERENCES public.orders(id))");', ['migration.foreign-key:1']],
    [$package, '<?php DB::statement("ALTER TABLE lines ADD COLUMN order_id uuid REFERENCES orders");', ['migration.foreign-key:1']],
    [$package, '<?php DB::statement("ALTER TABLE lines ADD FOREIGN /* constraint */ KEY (order_id) REFERENCES orders(id)");', ['migration.foreign-key:1']],
    [$package, '<?php DB::statement(\'CREATE TABLE "lines" ("order_id" uuid REFERENCES "orders" ("id"))\');', ['migration.foreign-key:1']],
    [$package, "<?php\nDB::unprepared(<<<'SQL'\nCREATE TABLE lines (order_id uuid REFERENCES orders(id))\nSQL\n);", ['migration.foreign-key:3']],
    [$package, '<?php DB::statement("ALTER TABLE lines DROP CONSTRAINT lines_order_fk");', []],
    [$package, '<?php DB::statement("CREATE TABLE lines (note text DEFAULT \'FOREIGN KEY (order_id)\')");', []],
    [$package, '<?php DB::statement("CREATE TABLE lines (note text /* REFERENCES orders(id) */)");', []],
    [$package, '<?php DB::statement("SELECT * FROM references_table");', []],
    [$demo, '<?php DB::statement("CREATE TABLE lines (order_id uuid REFERENCES orders(id))");', []],
];

foreach ($cases as [$path, $source, $expected]) {
    $actual = array_map(static fn (array $violation): string => $violation['rule'] . ':' . $violation['line'], migrationPolicyViolations($path, $source));
    if ($actual !== $expected) {
        throw new RuntimeException('Unexpected scan result: ' . $source);
    }
}

$paths = [
    $package => true,
    'packages/commerce-support/database/migrations/create_table.php.stub' => true,
    $demo => true,
    'tests/database/migrations/cart/create_cart.php' => true,
    'packages/addressing/src/Database/Migrations/SpatialSchema.php' => true,
    'packages/cart/src/Features/Checkout/Database/Migrations/CreateCheckout.php' => true,
    'packages/cart/src/Controller.php' => false,
    'packages/cart/database/factories/CartFactory.php' => false,
    'packages/cart/resources/boost/skills/assets/database/migrations/test.php' => false,
];

foreach ($paths as $path => $expected) {
    if (migrationPolicyPath($path) !== $expected) {
        throw new RuntimeException('Unexpected migration path: ' . $path);
    }
}

$source = '<?php $table->softDeletes();';
$blob = sha1('blob ' . strlen($source) . "\0" . $source);
$baseline = [$package => $blob];
$ratchet = [
    [$package, $source, 'migration.soft-delete', $baseline, false, false],
    [$package, $source, 'migration.soft-delete', $baseline, true, true],
    [$package, $source . ' ', 'migration.soft-delete', $baseline, false, true],
    [$package, $source, 'migration.jsonb', $baseline, false, true],
    [$package, $source, 'migration.soft-delete', [], false, true],
    ['packages/other/database/migrations/new.php', $source, 'migration.soft-delete', $baseline, false, true],
];

foreach ($ratchet as [$path, $contents, $rule, $debt, $strict, $expected]) {
    if (migrationPolicyIsBlocking($path, $contents, $rule, $debt, $strict) !== $expected) {
        throw new RuntimeException('Unexpected migration debt decision: ' . $path);
    }
}

$frozen = frozenMigrationDebt();
$frozenPath = array_key_first($frozen);
$debtCases = [
    [$frozen, []],
    [[], []],
    [array_slice($frozen, 1, 2, true), []],
    [[$frozenPath => str_repeat('0', 40)], [$frozenPath]],
    [[$package => $frozen[$frozenPath]], [$package]],
    [[$frozenPath => null], [$frozenPath]],
    [[0 => $frozen[$frozenPath]], [0]],
];

foreach ($debtCases as [$debt, $expected]) {
    if (migrationDebtErrors($debt) !== $expected) {
        throw new RuntimeException('Unexpected frozen debt validation result.');
    }
}

$runtimeCases = [
    ['<?php use Illuminate\Database\Eloquent\SoftDeletes;', 1],
    ['<?php use Illuminate\Database\Eloquent\SoftDeletes as DeletesSoftly;', 1],
    ['<?php class Example { use \Illuminate\Database\Eloquent\SoftDeletes; }', 1],
    ['<?php class Example { use SoftDeletes; }', 1],
    ['<?php use Illuminate\Database\Eloquent\{Model, SoftDeletes as DeletesSoftly};', 1],
    ['<?php class Example { use softdeletes; }', 1],
    ['<?php $field = "deleted_at";', 0],
    ['<?php // use SoftDeletes;', 0],
    ['<?php $text = "SoftDeletes";', 0],
    ['<?php use Other\SoftDeletesMetadata;', 0],
];

foreach ($runtimeCases as [$source, $expected]) {
    if (count(runtimePolicyViolations($source)) !== $expected) {
        throw new RuntimeException('Unexpected runtime scan result: ' . $source);
    }
}

$runtimePaths = [
    'packages/cart/src/Models/Cart.php' => true,
    'packages/chip/src/Features/Send/Data/BankAccount.php' => true,
    'packages/cart/database/migrations/create_cart.php' => false,
    'packages/cart/resources/boost/skills/assets/src/Example.php' => false,
    'tests/src/Cart/Unit/CartTest.php' => false,
];

foreach ($runtimePaths as $path => $expected) {
    if (runtimePolicyPath($path) !== $expected) {
        throw new RuntimeException('Unexpected runtime path: ' . $path);
    }
}

fwrite(STDOUT, sprintf('%d migration policy fixture checks passed.%s', count($cases) + count($paths) + count($ratchet) + count($debtCases) + count($runtimeCases) + count($runtimePaths), PHP_EOL));
