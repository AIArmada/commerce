<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Support\PostgresTestDatabase;
use AIArmada\CommerceSupport\SupportServiceProvider;
use AIArmada\Products\Actions\EnsureProductBySlug;
use AIArmada\Products\ProductsServiceProvider;
use Orchestra\Testbench\TestCase;
use Spatie\Sluggable\SluggableServiceProvider;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $schema, $directory, $slot] = $argv;

if (preg_match('/^products_ensure_[a-f0-9]{16}$/D', $schema) !== 1 || ! is_dir($directory) || ! in_array($slot, ['0', '1'], true)) {
    throw new InvalidArgumentException('Invalid product race worker arguments.');
}

$worker = new class('worker') extends TestCase
{
    private string $schema;

    public function bootForWorker(string $schema): void
    {
        $this->schema = $schema;
        $this->setUp();
    }

    protected function getPackageProviders($app): array
    {
        return [
            SluggableServiceProvider::class,
            SupportServiceProvider::class,
            ProductsServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set([
            'database.default' => 'products_pg',
            'database.connections.products_pg' => [
                ...PostgresTestDatabase::configuration(),
                'search_path' => $this->schema,
            ],
            'cache.default' => 'array',
            'session.driver' => 'array',
            'products.owner.enabled' => false,
            'activitylog.enabled' => false,
            'audit.enabled' => false,
        ]);
    }
};

$worker->bootForWorker($schema);
touch($directory . '/ready-' . $slot);
$deadline = microtime(true) + 30;

while (! is_file($directory . '/ready-0') || ! is_file($directory . '/ready-1')) {
    if (microtime(true) >= $deadline) {
        throw new RuntimeException('Product race barrier timed out.');
    }

    usleep(10000);
}

$product = app(EnsureProductBySlug::class)->execute('concurrent-ensure-slug', [
    'name' => 'Concurrent Product ' . $slot,
    'price' => 1000,
]);

file_put_contents($directory . '/result-' . $slot . '.json', json_encode([
    'id' => (string) $product->getKey(),
    'slug' => $product->slug,
], JSON_THROW_ON_ERROR));
