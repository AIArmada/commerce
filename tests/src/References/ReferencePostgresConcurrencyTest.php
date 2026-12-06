<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Support\PostgresTestDatabase;
use AIArmada\References\Actions\GuardContributorDeletionAction;
use AIArmada\References\Actions\SyncReferenceContributors;
use AIArmada\References\Enums\ReferenceContributorRole;
use AIArmada\References\Enums\ReferenceRecordKind;
use AIArmada\References\Enums\ReferenceType;
use AIArmada\References\Exceptions\ContributorInUseException;
use AIArmada\References\Models\Reference;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

test('serializes hierarchy moves without blocking ordinary child edits on PostgreSQL', function (): void {
    $schema = 'references_test_' . bin2hex(random_bytes(8));
    $connection = [...PostgresTestDatabase::configuration(), 'search_path' => $schema];

    config([
        'database.connections.references_first' => $connection,
        'database.connections.references_second' => $connection,
        'references.owner.enabled' => false,
    ]);

    $first = DB::connection('references_first');
    $second = DB::connection('references_second');
    $first->statement("CREATE SCHEMA {$schema}");

    try {
        expect(Artisan::call('migrate', [
            '--database' => 'references_first',
            '--path' => dirname(__DIR__, 3) . '/packages/references/database/migrations',
            '--realpath' => true,
            '--force' => true,
        ]))->toBe(0);

        expect($first->selectOne('SELECT pg_backend_pid() AS pid')->pid)
            ->not->toBe($second->selectOne('SELECT pg_backend_pid() AS pid')->pid);

        $origin = Reference::on('references_first')->create(['type' => ReferenceType::Book, 'title' => 'Origin Work']);
        $destination = Reference::on('references_first')->create(['type' => ReferenceType::Book, 'title' => 'Destination Work']);
        $edition = Reference::on('references_first')->create([
            'type' => ReferenceType::Book,
            'title' => 'Moving Edition',
            'record_kind' => ReferenceRecordKind::Edition,
            'parent_id' => $origin->getKey(),
        ]);
        $second->statement("SET lock_timeout = '1s'");

        $first->transaction(function () use ($origin, $destination, $edition): void {
            Reference::on('references_first')->create([
                'type' => ReferenceType::Book,
                'title' => 'New Sibling',
                'record_kind' => ReferenceRecordKind::Edition,
                'parent_id' => $origin->getKey(),
            ]);

            $editable = Reference::on('references_second')->findOrFail($edition->getKey());
            expect($editable->update(['title' => 'Edited Edition']))->toBeTrue()
                ->and(fn (): bool => $editable->update(['parent_id' => $destination->getKey()]))
                ->toThrow(QueryException::class, '55P03');
        });

        $edition = Reference::on('references_second')->findOrFail($edition->getKey());
        expect($edition->title)->toBe('Edited Edition')
            ->and($edition->update(['parent_id' => $destination->getKey()]))->toBeTrue()
            ->and($edition->fresh()->parent_id)->toBe($destination->getKey());
    } finally {
        DB::purge('references_second');
        $first->statement("DROP SCHEMA {$schema} CASCADE");
        DB::purge('references_first');
    }
});

test('serializes contributor attachment and deletion on PostgreSQL in both directions', function (): void {
    $schema = 'references_test_' . bin2hex(random_bytes(8));
    $connection = [...PostgresTestDatabase::configuration(), 'search_path' => $schema];

    config([
        'database.connections.references_first' => $connection,
        'database.connections.references_second' => $connection,
        'references.owner.enabled' => false,
    ]);

    $first = DB::connection('references_first');
    $second = DB::connection('references_second');
    $first->statement("CREATE SCHEMA {$schema}");

    try {
        expect(Artisan::call('migrate', [
            '--database' => 'references_first',
            '--path' => dirname(__DIR__, 3) . '/packages/references/database/migrations',
            '--realpath' => true,
            '--force' => true,
        ]))->toBe(0);

        expect($first->selectOne('SELECT pg_backend_pid() AS pid')->pid)
            ->not->toBe($second->selectOne('SELECT pg_backend_pid() AS pid')->pid);

        $first->getSchemaBuilder()->create('media', function (Blueprint $table): void {
            $table->id();
            $table->uuidMorphs('model');
            $table->uuid()->nullable()->unique();
            $table->string('collection_name');
            $table->string('name');
            $table->string('file_name');
            $table->string('mime_type')->nullable();
            $table->string('disk');
            $table->string('conversions_disk')->nullable();
            $table->unsignedBigInteger('size');
            $table->jsonb('manipulations');
            $table->jsonb('custom_properties');
            $table->jsonb('generated_conversions');
            $table->jsonb('responsive_images');
            $table->unsignedInteger('order_column')->nullable()->index();
            $table->nullableTimestamps();
        });

        $work = Reference::on('references_first')->create(['type' => ReferenceType::Book, 'title' => 'Work']);
        $target = Reference::on('references_first')->create(['type' => ReferenceType::Book, 'title' => 'Contributor']);
        $secondWork = Reference::on('references_second')->findOrFail($work->getKey());
        $secondTarget = Reference::on('references_second')->findOrFail($target->getKey());
        $guard = new GuardContributorDeletionAction;
        $sync = new SyncReferenceContributors;
        $ids = [(string) $target->getKey()];
        $second->statement("SET lock_timeout = '1s'");

        $first->transaction(function () use ($guard, $sync, $target, $secondWork, $ids): void {
            $guard->handle($target);

            expect(fn () => $sync->handle($secondWork, ReferenceContributorRole::Editor, Reference::class, $ids))
                ->toThrow(QueryException::class, '55P03');
        });

        $first->transaction(function () use ($sync, $guard, $work, $secondTarget, $second, $ids): void {
            $sync->handle($work, ReferenceContributorRole::Editor, Reference::class, $ids);

            expect(fn () => $second->transaction(fn () => $guard->handle($secondTarget)))
                ->toThrow(QueryException::class, '55P03');
        });

        expect(fn () => $second->transaction(fn () => $guard->handle($secondTarget)))
            ->toThrow(ContributorInUseException::class);

        $sync->handle($work, ReferenceContributorRole::Editor, Reference::class, []);
        $first->transaction(function () use ($guard, $target): void {
            $guard->handle($target);
            expect($target->delete())->toBeTrue();
        });

        expect(fn () => $sync->handle($secondWork, ReferenceContributorRole::Editor, Reference::class, $ids))
            ->toThrow(InvalidArgumentException::class, 'missing or outside');
    } finally {
        DB::purge('references_second');
        $first->statement("DROP SCHEMA {$schema} CASCADE");
        DB::purge('references_first');
    }
});
