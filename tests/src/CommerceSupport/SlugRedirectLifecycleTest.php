<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\ExtractionRaceDatabase;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Features\SlugRedirects\Actions\DeleteSlugRedirectAction;
use AIArmada\CommerceSupport\Features\SlugRedirects\Actions\MarkSlugRedirectUsedAction;
use AIArmada\CommerceSupport\Features\SlugRedirects\Actions\PurgeSlugRedirectsAction;
use AIArmada\CommerceSupport\Features\SlugRedirects\Actions\RecordSlugRedirectAction;
use AIArmada\CommerceSupport\Features\SlugRedirects\Actions\ResolveSlugRedirectAction;
use AIArmada\CommerceSupport\Features\SlugRedirects\Actions\SaveSlugRedirectAction;
use AIArmada\CommerceSupport\Features\SlugRedirects\Models\SlugRedirect;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $migration = require dirname(__DIR__, 3) . '/packages/commerce-support/database/migrations/1970_01_01_000011_create_slug_redirects_table.php.stub';
    $migration->up();
});

it('flattens historical redirects when a slug changes and reclaims an old canonical path', function (): void {
    $target = User::factory()->create();
    $record = app(RecordSlugRedirectAction::class);
    $resolve = app(ResolveSlugRedirectAction::class);

    $record->execute($target, 'second', '/second', 'first', '/first');
    $record->execute($target, 'third', '/third', 'second', '/second');

    expect($resolve->execute('/first')->destination_path)->toBe('/third')
        ->and($resolve->execute('/second')->destination_path)->toBe('/third');

    $record->execute($target, 'first', '/first', 'third', '/third');

    expect($resolve->execute('/first'))->toBeNull()
        ->and($resolve->execute('/second')->destination_path)->toBe('/first')
        ->and($resolve->execute('/third')->destination_path)->toBe('/first');

    $id = $resolve->execute('/third')->id;
    app(MarkSlugRedirectUsedAction::class)->execute($id);

    expect(SlugRedirect::query()->findOrFail($id)->redirect_count)->toBe(1);
});

it('rejects a self redirect, a cross-record source takeover and a chained destination', function (): void {
    $first = User::factory()->create();
    $second = User::factory()->create();
    $save = app(SaveSlugRedirectAction::class);

    $save->execute($first, 'old', '/old', 'new', '/new');

    expect(fn () => $save->execute($first, 'new', '/new', 'old', '/old'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $save->execute($second, 'old', '/old', 'other', '/other'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $save->execute($first, 'new', '/new', 'new', '/new'))->toThrow(InvalidArgumentException::class);
});

it('honors deletion vetoes in the canonical redirect writer', function (): void {
    $target = User::factory()->create();
    $redirect = app(SaveSlugRedirectAction::class)->execute($target, 'old', '/old', 'new', '/new');
    Event::listen('eloquent.deleting: ' . SlugRedirect::class, static fn (SlugRedirect $record): ?bool => $record->id === $redirect->id ? false : null);

    expect(app(DeleteSlugRedirectAction::class)->execute($redirect->id))->toBeFalse()
        ->and(SlugRedirect::query()->whereKey($redirect->id)->exists())->toBeTrue();
});

it('indexes destination equality for long multibyte paths with a PostgreSQL hash index', function (): void {
    $target = User::factory()->create();
    $path = '/' . str_repeat('界', 1800);
    $save = app(SaveSlugRedirectAction::class);
    $redirect = $save->execute($target, 'old', '/old-long-destination', 'new', $path);

    $schema = $redirect->getConnection()->getSchemaBuilder();
    $indexes = collect($schema->getIndexes($redirect->getTable()));

    expect($indexes->contains(static fn (array $index): bool => $index['columns'] === ['destination_path'] && $index['type'] === 'hash'))->toBeTrue()
        ->and(SlugRedirect::query()->where('destination_path', $path)->exists())->toBeTrue();

    $connection = $redirect->getConnection();
    $connection->transaction(function () use ($connection, $path, $redirect): void {
        $connection->statement('SET LOCAL enable_seqscan = off');
        $plan = $connection->selectOne('EXPLAIN (FORMAT JSON) SELECT id FROM ' . $connection->getQueryGrammar()->wrapTable($redirect->getTable()) . ' WHERE destination_path = ?', [$path]);
        $json = (array) $plan;
        expect((string) reset($json))->toContain('destination_path_index');
        $connection->statement('SET LOCAL enable_seqscan = on');
    });
});

it('serializes redirect graph changes with two PostgreSQL connections in both orders', function (): void {
    ExtractionRaceDatabase::run('commerce-support', function (ExtractionRaceDatabase $race): void {
        $migration = require dirname(__DIR__, 3) . '/packages/commerce-support/database/migrations/1970_01_01_000011_create_slug_redirects_table.php.stub';
        $migration->up();

        $target = User::factory()->create();
        $id = (string) $target->getKey();
        $reference = new RecordReference($target->getMorphClass(), $id);
        $record = app(RecordSlugRedirectAction::class);
        $save = app(SaveSlugRedirectAction::class);
        $purge = app(PurgeSlugRedirectsAction::class);
        $delete = app(DeleteSlugRedirectAction::class);
        $resolve = app(ResolveSlugRedirectAction::class);

        $record->execute($target, 'second', '/second', 'first', '/first');
        $redirectId = $resolve->execute('/first')->id;

        $race->blocked(
            fn () => $record->execute($target, 'third', '/third', 'second', '/second'),
            fn () => $purge->execute($reference),
        );
        expect($resolve->execute('/first')->destination_path)->toBe('/third')
            ->and($resolve->execute('/second')->destination_path)->toBe('/third');

        $race->blocked(
            fn () => $purge->execute($reference),
            fn () => $save->execute(User::query()->findOrFail($id), 'first', '/first', 'third', '/third'),
        );
        expect($resolve->execute('/first'))->toBeNull()
            ->and($resolve->execute('/second'))->toBeNull();

        $race->onSecond(fn () => $save->execute(User::query()->findOrFail($id), 'first', '/first', 'third', '/third'));
        $redirect = $resolve->execute('/first');
        expect($redirect->destination_path)->toBe('/third')
            ->and($redirect->id)->not->toBe($redirectId);

        $race->blocked(
            fn () => $delete->execute($redirect->id),
            fn () => $record->execute(User::query()->findOrFail($id), 'fourth', '/fourth', 'third', '/third'),
        );
        expect($resolve->execute('/first'))->toBeNull();
        $race->onSecond(fn () => $record->execute(User::query()->findOrFail($id), 'fourth', '/fourth', 'third', '/third'));
        expect($resolve->execute('/third')->destination_path)->toBe('/fourth');
    });
});

it('does not require a target row lock to purge while a canonical slug caller holds it', function (): void {
    ExtractionRaceDatabase::run('commerce-support', function (ExtractionRaceDatabase $race): void {
        $migration = require dirname(__DIR__, 3) . '/packages/commerce-support/database/migrations/1970_01_01_000011_create_slug_redirects_table.php.stub';
        $migration->up();

        $target = User::factory()->create();
        $record = app(RecordSlugRedirectAction::class);
        $purge = app(PurgeSlugRedirectsAction::class);
        $record->execute($target, 'second', '/second', 'first', '/first');
        $reference = new RecordReference($target->getMorphClass(), (string) $target->getKey());

        $target->getConnection()->transaction(function () use ($race, $target, $purge, $reference, $record): void {
            User::query()->whereKey($target->getKey())->lockForUpdate()->firstOrFail();
            expect($race->onSecond(fn () => $purge->execute($reference)))->toBe(1);

            expect($record->execute($target, 'third', '/third', 'second', '/second'))->toBeTrue();
        });

        expect(app(ResolveSlugRedirectAction::class)->execute('/second')->destination_path)->toBe('/third');
    });
});

it('preserves exact source uniqueness when a long multibyte destination becomes historical', function (): void {
    $target = User::factory()->create();
    $path = '/' . implode('', array_map(static fn (int $index): string => mb_chr(0x4E00 + ($index * 7919 % 20902)), range(0, 1799)));
    $record = app(RecordSlugRedirectAction::class);
    $resolve = app(ResolveSlugRedirectAction::class);

    $record->execute($target, 'long', $path, 'old', '/old');
    $record->execute($target, 'next', '/next', 'long', $path);

    $redirect = $resolve->execute($path);
    expect($redirect->destination_path)->toBe('/next')
        ->and($resolve->execute('/old')->destination_path)->toBe('/next');

    $duplicate = $redirect->replicate();
    expect(fn () => $redirect->getConnection()->transaction(fn () => $duplicate->saveOrFail()))->toThrow(QueryException::class, '23P01');
    expect(SlugRedirect::query()->where('source_path', $path)->count())->toBe(1);
});
