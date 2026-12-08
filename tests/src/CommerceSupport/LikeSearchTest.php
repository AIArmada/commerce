<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\IdentifierExpression;
use AIArmada\CommerceSupport\Support\LikeSearch;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    Schema::dropIfExists('like_search_probe');

    Schema::create('like_search_probe', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });

    DB::table('like_search_probe')->insert([
        ['name' => '100% cotton'],
        ['name' => '1000 thread cotton'],
        ['name' => 'a_b test'],
        ['name' => 'axb mark'],
        ['name' => 'plain'],
    ]);
});

it('escapes like wildcards for literal matching', function (): void {
    expect(LikeSearch::escape('100%'))->toBe('100\\%')
        ->and(LikeSearch::escape('a_b'))->toBe('a\\_b')
        ->and(LikeSearch::escape('back\\slash'))->toBe('back\\\\slash')
        ->and(LikeSearch::escape('plain'))->toBe('plain');
});

it('builds contains, prefix, and suffix patterns', function (): void {
    expect(LikeSearch::contains('100%'))->toBe('%100\\%%')
        ->and(LikeSearch::startsWith('a_b'))->toBe('a\\_b%')
        ->and(LikeSearch::endsWith('100%'))->toBe('%100\\%');
});

it('matches escaped percent signs literally on PostgreSQL', function (): void {
    $names = LikeSearch::whereLike(DB::table('like_search_probe'), 'name', LikeSearch::contains('100%'))
        ->pluck('name')
        ->all();

    expect($names)->toBe(['100% cotton']);
});

it('matches escaped underscores literally on PostgreSQL', function (): void {
    $names = LikeSearch::whereLike(DB::table('like_search_probe'), 'name', LikeSearch::contains('a_b'))
        ->pluck('name')
        ->all();

    expect($names)->toBe(['a_b test']);
});

it('supports or-chained like predicates', function (): void {
    $names = LikeSearch::whereLike(DB::table('like_search_probe'), 'name', LikeSearch::contains('plain'));
    $names = LikeSearch::orWhereLike($names, 'name', LikeSearch::contains('100%'));

    expect($names->pluck('name')->sort()->values()->all())->toBe(['100% cotton', 'plain']);
});

it('matches prefixes and suffixes on PostgreSQL', function (): void {
    $prefixed = LikeSearch::whereLike(DB::table('like_search_probe'), 'name', LikeSearch::startsWith('100%'))
        ->pluck('name')
        ->all();

    $suffixed = LikeSearch::whereLike(DB::table('like_search_probe'), 'name', LikeSearch::endsWith('cotton'))
        ->pluck('name')
        ->sort()
        ->values()
        ->all();

    expect($prefixed)->toBe(['100% cotton'])
        ->and($suffixed)->toBe(['100% cotton', '1000 thread cotton']);
});

it('uses the native PostgreSQL case-insensitive predicate with bound escaped input', function (): void {
    $pattern = LikeSearch::contains('100%');
    $query = LikeSearch::whereLike(DB::table('like_search_probe'), 'name', $pattern);

    expect(mb_strtolower($query->toSql()))->toContain('ilike ?')
        ->and($query->getBindings())->toBe([$pattern])
        ->and($query->pluck('name')->all())->toBe(['100% cotton']);
});

it('matches escaped backslashes and case-insensitive input on PostgreSQL', function (): void {
    DB::table('like_search_probe')->insert([
        ['name' => 'Back\\slash Academy'],
        ['name' => 'Backslash Academy'],
    ]);

    $names = LikeSearch::whereLike(DB::table('like_search_probe'), 'name', LikeSearch::contains('BACK\\SLASH'))
        ->pluck('name')
        ->all();

    expect($names)->toBe(['Back\\slash Academy']);
});

it('supports grammar-quoted cast expressions with bound search patterns', function (): void {
    $id = DB::table('like_search_probe')->where('name', 'plain')->value('id');
    $pattern = LikeSearch::contains((string) $id);
    $query = LikeSearch::whereLike(DB::table('like_search_probe'), new IdentifierExpression('CAST(%s AS TEXT)', ['like_search_probe.id']), $pattern);

    expect($query->getBindings())->toBe([$pattern])
        ->and($query->pluck('name')->all())->toBe(['plain']);
});

it('exposes the escape clause for expression predicates', function (): void {
    expect(LikeSearch::escapeClause())->toBe("ESCAPE '\\'");
});

it('quotes qualified identifiers without interpolating bound values', function (): void {
    $query = DB::table('like_search_probe')
        ->whereRaw(new IdentifierExpression('%s = ?', ['like_search_probe.name']), ['100% cotton']);

    expect($query->getBindings())->toBe(['100% cotton'])
        ->and($query->pluck('name')->all())->toBe(['100% cotton']);
});

it('supports grammar-quoted identifiers in aggregate selections', function (): void {
    $count = DB::table('like_search_probe')
        ->select(new IdentifierExpression('COUNT(%s) AS total', ['like_search_probe.id']))
        ->value('total');

    expect((int) $count)->toBe(5);
});

it('composes nested expressions and quotes table aliases with connection prefixes', function (): void {
    $connection = new PostgresConnection(DB::connection()->getPdo(), '', 'tenant_', ['driver' => 'pgsql']);
    $builder = new QueryBuilder($connection);
    $inner = new IdentifierExpression(
        '(SELECT COUNT(*) FROM %s WHERE %s = %s)',
        ['entries as related', 'related.id', 'parents.id'],
        [0],
    );
    $query = $builder->from('parents')
        ->select(new IdentifierExpression('COALESCE(%s, 0) AS total', [$inner]));

    expect($query->toSql())->toContain('FROM "tenant_entries" as "tenant_related"')
        ->and($query->toSql())->toContain('"tenant_related"."id" = "tenant_parents"."id"')
        ->and($query->getBindings())->toBe([]);
});
