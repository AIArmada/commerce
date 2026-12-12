<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Docs\Contracts\DocumentVersions;
use AIArmada\Docs\Data\DocType;
use AIArmada\Docs\Features\Versioning\Models\DocVersion;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\Runtime\DocumentRecords;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    config()->set('docs.owner.enabled', true);
    config()->set('docs.owner.include_global', false);
    config()->set('docs.owner.auto_assign_on_create', true);
});

test('deleteForDocument rejects a cross-owner document and keeps its versions', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Docs Owner A',
        'email' => 'docs-owner-a@example.test',
        'password' => bcrypt('password'),
    ]);
    $ownerB = User::query()->create([
        'name' => 'Docs Owner B',
        'email' => 'docs-owner-b@example.test',
        'password' => bcrypt('password'),
    ]);

    $doc = app(DocumentRecords::class)->createFromType(DocType::Invoice, [
        'total_minor' => 100,
        'currency' => 'MYR',
    ], $ownerA);

    expect(fn (): mixed => OwnerContext::withOwner($ownerB, fn (): mixed => app(DocumentVersions::class)->deleteForDocument((string) $doc->getKey())))
        ->toThrow(AuthorizationException::class);

    expect(DocVersion::query()->withoutOwnerScope()->where('doc_id', $doc->getKey())->count())->toBeGreaterThan(0);
});

test('deleteForDocument deletes versions for the owning tenant', function (): void {
    $owner = User::query()->create([
        'name' => 'Docs Version Owner',
        'email' => 'docs-version-owner@example.test',
        'password' => bcrypt('password'),
    ]);

    $doc = app(DocumentRecords::class)->createFromType(DocType::Invoice, [
        'total_minor' => 100,
        'currency' => 'MYR',
    ], $owner);

    OwnerContext::withOwner($owner, function () use ($doc): void {
        app(DocumentVersions::class)->deleteForDocument((string) $doc->getKey());
    });

    expect(DocVersion::query()->withoutOwnerScope()->where('doc_id', $doc->getKey())->count())->toBe(0)
        ->and(Doc::query()->withoutOwnerScope()->whereKey($doc->getKey())->exists())->toBeTrue();
});

test('checks document ownership and acquires the row lock in a single query', function (): void {
    config()->set('docs.owner.include_global', true);

    $owner = User::factory()->create();
    $doc = app(DocumentRecords::class)->createFromType(DocType::Invoice, [
        'total_minor' => 100,
        'currency' => 'MYR',
    ], $owner);

    $connection = DB::connection($doc->getConnectionName());
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        OwnerContext::withOwner($owner, fn () => app(DocumentVersions::class)->deleteForDocument((string) $doc->getKey()));
        $queries = $connection->getQueryLog();
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    $documentReads = array_values(array_filter($queries, static fn (array $query): bool => str_starts_with($query['query'], 'select ')
        && str_contains($query['query'], 'from "'.$doc->getTable().'"')));

    expect($documentReads)->toHaveCount(1)
        ->and($documentReads[0]['query'])->toContain('for update', '"owner_type"', '"owner_id"')
        ->and($documentReads[0]['bindings'])->toContain($owner->getMorphClass(), (string) $owner->getKey())
        ->and(DocVersion::query()->withoutOwnerScope()->where('doc_id', $doc->getKey())->count())->toBe(0);
});
