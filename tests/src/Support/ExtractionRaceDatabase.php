<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

final readonly class ExtractionRaceDatabase
{
    private function __construct(private Connection $first, private Connection $second) {}

    public static function run(string $package, Closure $test): void
    {
        $schema = 'extraction_race_' . bin2hex(random_bytes(8));
        $configuration = [...PostgresTestDatabase::configuration(), 'search_path' => $schema];
        $original = DB::getDefaultConnection();

        config([
            'database.connections.extraction_first' => $configuration,
            'database.connections.extraction_second' => $configuration,
        ]);

        $first = DB::connection('extraction_first');
        $second = DB::connection('extraction_second');
        $first->statement("CREATE SCHEMA {$schema}");

        try {
            expect(Artisan::call('migrate', [
                '--database' => 'extraction_first',
                '--path' => dirname(__DIR__, 3) . '/packages/' . $package . '/database/migrations',
                '--realpath' => true,
                '--force' => true,
            ]))->toBe(0);

            expect($first->selectOne('SELECT pg_backend_pid() AS pid')->pid)
                ->not->toBe($second->selectOne('SELECT pg_backend_pid() AS pid')->pid);

            $first->getSchemaBuilder()->create('users', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('name');
                $table->string('email')->unique();
                $table->string('password');
                $table->timestampTz('email_verified_at')->nullable()->useCurrent();
                $table->timestampsTz();
            });

            $second->statement("SET lock_timeout = '1s'");
            DB::setDefaultConnection('extraction_first');
            $test(new self($first, $second));
        } finally {
            DB::setDefaultConnection($original);
            DB::purge('extraction_second');
            $first->statement("DROP SCHEMA {$schema} CASCADE");
            DB::purge('extraction_first');
        }
    }

    public function blocked(Closure $winner, Closure $competitor): void
    {
        $this->first->transaction(function () use ($winner, $competitor): void {
            $winner();

            $this->onSecond(function () use ($competitor): void {
                expect($competitor)->toThrow(QueryException::class, '55P03');
            });
        });
    }

    public function onSecond(Closure $operation): mixed
    {
        DB::setDefaultConnection($this->second->getName());

        try {
            return $operation();
        } finally {
            DB::setDefaultConnection($this->first->getName());
        }
    }
}
