<?php

declare(strict_types=1);

use AIArmada\Products\Actions\EnsureProductBySlug;
use AIArmada\Products\Models\Product;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

it('provisions one product under concurrent PostgreSQL writes', function (): void {
    if (getenv('DB_CONNECTION') !== 'pgsql' || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('Run with DB_CONNECTION=pgsql and the pcntl extension.');
    }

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
        'products.features.owner.enabled' => false,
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
        $table->json('attribute_changes')->nullable();
        $table->json('properties')->nullable();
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

        $children = [];

        for ($index = 0; $index < 2; $index++) {
            $pid = pcntl_fork();

            if ($pid === 0) {
                DB::purge('products_pg');

                while (! file_exists($directory . '/start')) {
                    usleep(1000);
                }

                try {
                    $product = app(EnsureProductBySlug::class)->execute('concurrent-ensure-slug', [
                        'name' => 'Concurrent Product ' . $index,
                        'price' => 1000,
                    ]);

                    file_put_contents($directory . '/result-' . $index . '.json', json_encode([
                        'id' => (string) $product->getKey(),
                        'slug' => $product->slug,
                    ]));
                    exit(0);
                } catch (Throwable $throwable) {
                    file_put_contents($directory . '/result-' . $index . '.json', json_encode([
                        'error' => $throwable::class . ': ' . $throwable->getMessage(),
                    ]));
                    exit(1);
                }
            }

            $children[] = $pid;
        }

        touch($directory . '/start');

        $statuses = [];

        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $statuses[] = pcntl_wexitstatus($status);
        }

        $results = [];

        for ($index = 0; $index < 2; $index++) {
            $payload = json_decode((string) file_get_contents($directory . '/result-' . $index . '.json'), true);

            if (isset($payload['error'])) {
                $this->fail($payload['error']);
            }

            $results[] = $payload;
        }

        expect($statuses)->toBe([0, 0]);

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
