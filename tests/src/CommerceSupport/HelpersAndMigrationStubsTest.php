<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Support\Facades\Schema;

it('adds nullable morph IDs using Laravel default morph key types', function (): void {
    $tableName = 'commerce_morph_key_test';
    $originalMorphKeyType = SchemaBuilder::$defaultMorphKeyType;

    try {
        foreach ([
            'int' => 'int8',
            'uuid' => 'uuid',
            'ulid' => 'bpchar',
        ] as $morphKeyType => $expectedColumnType) {
            Schema::dropIfExists($tableName);
            Schema::defaultMorphKeyType($morphKeyType);

            Schema::create($tableName, function (Blueprint $table): void {
                commerce_morph_key($table, 'actor');
            });

            $column = collect(Schema::getColumns($tableName))
                ->firstWhere('name', 'actor_id');

            expect($column)->toBeArray()
                ->and($column['type_name'])->toBe($expectedColumnType)
                ->and($column['nullable'])->toBeTrue();
        }
    } finally {
        Schema::dropIfExists($tableName);
        Schema::defaultMorphKeyType($originalMorphKeyType);
    }
});

it('defines JSONB columns in package, demo and test migrations and published stubs', function (): void {
    $files = array_merge(
        glob(helpersAndMigrationStubsRepoPath('packages/*/database/migrations/*.{php,stub}'), GLOB_BRACE) ?: [],
        glob(helpersAndMigrationStubsRepoPath('demo/database/migrations/*.php')) ?: [],
        glob(helpersAndMigrationStubsRepoPath('tests/database/migrations/*.php')) ?: [],
        glob(helpersAndMigrationStubsRepoPath('tests/database/migrations/*/*.php')) ?: [],
    );

    expect($files)->not->toBeEmpty();

    foreach ($files as $file) {
        $contents = file_get_contents($file);

        expect($contents)->toBeString()
            ->not->toContain('commerce_json_column_type(')
            ->not->toMatch('/->json\\s*\\(/');
    }
});

it('creates the published support migration JSON columns as JSONB', function (): void {
    foreach ([
        '1970_01_01_000005_create_saved_searches_table.php.stub',
        '1970_01_01_000006_create_reports_table.php.stub',
        '1970_01_01_000007_create_notification_preferences_table.php.stub',
    ] as $stub) {
        (require helpersAndMigrationStubsRepoPath('packages/commerce-support/database/migrations/' . $stub))->up();
    }

    foreach ([
        'tags' => ['name', 'slug', 'description'],
        'webhook_calls' => ['headers', 'payload', 'attachments'],
        'saved_searches' => ['filters', 'meta'],
        'reports' => ['metadata'],
        'notification_preferences' => ['channels_ordering', 'fallback_channels', 'meta'],
    ] as $table => $columns) {
        foreach ($columns as $column) {
            expect(Schema::getColumnType($table, $column))->toBe('jsonb');
        }
    }

    expect(Schema::getColumnType('saved_searches', 'query'))->toBe('varchar')
        ->and(Schema::hasColumns('saved_searches', ['radius_km', 'lat', 'lng', 'notify']))->toBeTrue();
});

function helpersAndMigrationStubsRepoPath(string $relativePath): string
{
    return dirname(__DIR__, 3) . '/' . $relativePath;
}
