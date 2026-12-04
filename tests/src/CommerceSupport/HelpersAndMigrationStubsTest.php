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
            'int' => 'integer',
            'uuid' => 'varchar',
            'ulid' => 'varchar',
        ] as $morphKeyType => $expectedColumnType) {
            Schema::dropIfExists($tableName);
            Schema::defaultMorphKeyType($morphKeyType);

            Schema::create($tableName, function (Blueprint $table): void {
                commerce_morph_key($table, 'actor');
            });

            $column = collect(Schema::getColumns($tableName))
                ->firstWhere('name', 'actor_id');

            expect($column)->toBeArray()
                ->and($column['type'])->toBe($expectedColumnType)
                ->and($column['nullable'])->toBeTrue();
        }
    } finally {
        Schema::dropIfExists($tableName);
        Schema::defaultMorphKeyType($originalMorphKeyType);
    }
});

it('defines JSONB columns in every package migration and published stub', function (): void {
    $files = glob(helpersAndMigrationStubsRepoPath('packages/*/database/migrations/*.{php,stub}'), GLOB_BRACE) ?: [];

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
        'tags' => ['name', 'slug', 'description'],
        'webhook_calls' => ['headers', 'payload', 'attachments'],
        'saved_searches' => ['query', 'filters', 'meta'],
        'reports' => ['metadata'],
        'notification_preferences' => ['channels_ordering', 'fallback_channels', 'meta'],
    ] as $table => $columns) {
        foreach ($columns as $column) {
            expect(Schema::getColumnType($table, $column))->toBe('jsonb');
        }
    }
});

function helpersAndMigrationStubsRepoPath(string $relativePath): string
{
    return dirname(__DIR__, 3) . '/' . $relativePath;
}
