<?php

declare(strict_types=1);

require __DIR__ . '/check-schema-jsonb.php';

$cases = [
    ['<?php $table->json("a");', [1]],
    ["<?php\n\$table->\n /* comment */ JSON ('a');", [3]],
    ['<?php $table->jsonb("a")->nullable();', []],
    ['<?php $table?->json("a");', [1]],
    ['<?php $table->jsonSerialize(); json_encode([]);', []],
    ['<?php // $table->json("a");', []],
    ['<?php $text = \'$table->json("a");\';', []],
    ["<?php\n\$table->json('a');\n\$table->json('b');", [2, 3]],
];

foreach ($cases as [$source, $expected]) {
    if (schemaPlainJsonCallLines($source) !== $expected) {
        throw new RuntimeException('Unexpected scan result: ' . $source);
    }
}

$paths = [
    'packages/cart/database/migrations/create_cart.php' => true,
    'packages/commerce-support/database/migrations/create_table.php.stub' => true,
    'demo/database/migrations/create_users.php' => true,
    'tests/database/migrations/cart/create_cart.php' => true,
    'packages/cart/src/Controller.php' => false,
    'packages/cart/database/factories/CartFactory.php' => false,
    'packages/cart/resources/boost/skills/assets/database/migrations/test.php' => false,
];

foreach ($paths as $path => $expected) {
    if (schemaJsonbMigrationPath($path) !== $expected) {
        throw new RuntimeException('Unexpected migration path: ' . $path);
    }
}

fwrite(STDOUT, sprintf('%d schema policy fixture checks passed.%s', count($cases) + count($paths), PHP_EOL));
