<?php

declare(strict_types=1);

use AIArmada\Products\Models\Product;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

it('provisions one product under concurrent PostgreSQL writes', function (): void {
    $schema = 'products_ensure_' . bin2hex(random_bytes(8));
    $connection = [
        'driver' => 'pgsql',
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'port' => getenv('DB_PORT') ?: '5432',
        'database' => getenv('DB_DATABASE') ?: 'commerce_test',
        'username' => getenv('DB_USERNAME') ?: 'postgres',
        'password' => getenv('DB_PASSWORD') ?: '',
        'search_path' => $schema,
    ];

    config([
        'database.connections.products_pg' => $connection,
        'products.owner.enabled' => false,
        'activitylog.enabled' => false,
        'audit.enabled' => false,
    ]);

    $setup = DB::connection('products_pg');
    $setup->statement("CREATE SCHEMA {$schema}");
    $setup->getSchemaBuilder()->create('activity_log', function (Blueprint $table): void {
        $table->id();
        $table->string('log_name')->nullable()->index();
        $table->text('description');
        $table->nullableMorphs('subject', 'subject');
        $table->string('event')->nullable();
        $table->nullableMorphs('causer', 'causer');
        $table->jsonb('attribute_changes')->nullable();
        $table->jsonb('properties')->nullable();
        $table->timestamps();
    });

    $previousDefault = DB::getDefaultConnection();

    try {
        expect(Artisan::call('migrate', [
            '--database' => 'products_pg',
            '--path' => dirname(__DIR__, 3) . '/packages/products/database/migrations',
            '--realpath' => true,
            '--force' => true,
        ]))->toBe(0);

        DB::setDefaultConnection('products_pg');
        config(['database.default' => 'products_pg']);

        $directory = sys_get_temp_dir() . '/products-ensure-' . bin2hex(random_bytes(6));
        mkdir($directory);

        $workers = [];

        try {
            for ($index = 0; $index < 2; $index++) {
                $worker = new Process([PHP_BINARY, __DIR__ . '/EnsureProductBySlugRaceWorker.php', $schema, $directory, (string) $index]);
                $worker->setTimeout(60);
                $worker->start();
                $workers[] = $worker;
            }

            $results = [];

            foreach ($workers as $worker) {
                $worker->wait();
                expect($worker->isSuccessful())->toBeTrue($worker->getOutput() . $worker->getErrorOutput());
                $results[] = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }
        } finally {
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }

            foreach (glob($directory . '/ready-*') ?: [] as $file) {
                unlink($file);
            }

            rmdir($directory);
        }

        expect($results[0]['id'])->toBe($results[1]['id'])
            ->and($results[0]['slug'])->toBe('concurrent-ensure-slug')
            ->and(Product::on('products_pg')->where('slug', 'concurrent-ensure-slug')->count())->toBe(1);
    } finally {
        DB::setDefaultConnection($previousDefault);
        config(['database.default' => $previousDefault]);

        $setup->statement("DROP SCHEMA IF EXISTS {$schema} CASCADE");
        DB::purge('products_pg');
    }
});
