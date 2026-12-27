<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Support\PostgresTestDatabase;
use AIArmada\Products\Models\Product;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

it('provisions one product under concurrent PostgreSQL writes', function (): void {
    $schema = 'products_ensure_' . bin2hex(random_bytes(8));
    $connection = [
        ...PostgresTestDatabase::configuration(),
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
    $previousDefault = DB::getDefaultConnection();

    try {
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

            foreach ($workers as $slot => $worker) {
                $worker->wait();
                $diagnostics = $worker->getOutput() . $worker->getErrorOutput();
                $resultPath = $directory . '/result-' . $slot . '.json';
                expect($worker->isSuccessful())->toBeTrue($diagnostics);
                expect(is_file($resultPath))->toBeTrue($diagnostics);
                $results[] = json_decode(file_get_contents($resultPath), true, flags: JSON_THROW_ON_ERROR);
            }
        } finally {
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }

            foreach (glob($directory . '/*') ?: [] as $file) {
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
