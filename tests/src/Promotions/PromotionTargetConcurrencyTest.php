<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Support\PostgresTestDatabase;
use AIArmada\Promotions\Actions\DeletePromotion;
use AIArmada\Promotions\Models\Promotion;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** @param Closure(Connection, Connection): void $test */
function withPromotionTargetConnections(Closure $test): void
{
    $original = DB::getDefaultConnection();
    $configuration = PostgresTestDatabase::isolatedConfiguration();

    config([
        'database.connections.promotion_first' => $configuration,
        'database.connections.promotion_second' => $configuration,
        'promotions.owner.enabled' => false,
        'activitylog.enabled' => false,
        'audit.enabled' => false,
    ]);

    $first = DB::connection('promotion_first');
    $second = DB::connection('promotion_second');

    try {
        DB::setDefaultConnection('promotion_first');
        Schema::clearResolvedInstance('db.schema');

        $migration = require dirname(__DIR__, 3) . '/packages/promotions/database/migrations/2001_06_01_000001_create_promotions_table.php';
        $migration->up();

        $first->getSchemaBuilder()->table('promotionables', function (Blueprint $table): void {
            $table->dropForeign(['promotion_id']);
        });
        $second->statement("SET lock_timeout = '500ms'");

        $test($first, $second);
    } finally {
        foreach ([$first, $second] as $connection) {
            while ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
        }

        DB::setDefaultConnection($original);
        Schema::clearResolvedInstance('db.schema');
        DB::purge('promotion_second');
        DB::purge('promotion_first');
    }
}

it('serializes promotion deletion behind an in-flight target attachment', function (): void {
    withPromotionTargetConnections(function (Connection $first, Connection $second): void {
        $promotion = Promotion::factory()->automatic()->create();
        $targetId = (string) Str::uuid();

        $first->beginTransaction();
        $promotion->products()->attach($targetId);

        DB::setDefaultConnection('promotion_second');
        $competing = Promotion::query()->findOrFail($promotion->id);

        expect(fn () => app(DeletePromotion::class)->handle($competing))
            ->toThrow(QueryException::class, '55P03')
            ->and($second->table('promotionables')->where('promotion_id', $promotion->id)->exists())->toBeFalse();

        $first->commit();

        expect($second->table('promotionables')->where('promotion_id', $promotion->id)->count())->toBe(1)
            ->and(app(DeletePromotion::class)->handle($competing))->toBeTrue()
            ->and($second->table('promotions')->where('id', $promotion->id)->exists())->toBeFalse()
            ->and($second->table('promotionables')->where('promotion_id', $promotion->id)->exists())->toBeFalse();
    });
});

it('serializes target attachment behind an in-flight promotion deletion', function (bool $commit): void {
    withPromotionTargetConnections(function (Connection $first, Connection $second) use ($commit): void {
        $promotion = Promotion::factory()->automatic()->create();
        $targetId = (string) Str::uuid();
        $promotion->categories()->attach($targetId);

        $competing = Promotion::on('promotion_second')->findOrFail($promotion->id);

        $first->beginTransaction();
        expect(app(DeletePromotion::class)->handle($promotion))->toBeTrue();

        DB::setDefaultConnection('promotion_second');
        $newTargetId = (string) Str::uuid();

        expect(fn () => $competing->categories()->attach($newTargetId))->toThrow(QueryException::class, '55P03');

        if ($commit) {
            $first->commit();

            expect(fn () => $competing->categories()->attach($newTargetId))->toThrow(ModelNotFoundException::class);
            expect($second->table('promotions')->where('id', $promotion->id)->exists())->toBeFalse()
                ->and($second->table('promotionables')->where('promotion_id', $promotion->id)->exists())->toBeFalse();

            return;
        }

        $first->rollBack();
        $competing->categories()->attach($newTargetId);

        expect($second->table('promotions')->where('id', $promotion->id)->exists())->toBeTrue()
            ->and($second->table('promotionables')->where('promotion_id', $promotion->id)->count())->toBe(2);
    });
})->with([
    'commit' => true,
    'rollback' => false,
]);

it('keeps deletion and target cleanup on the selected promotion connection', function (): void {
    withPromotionTargetConnections(function (Connection $first, Connection $second): void {
        $promotion = Promotion::factory()->automatic()->create();
        $promotion->products()->attach((string) Str::uuid());
        $selected = Promotion::on('promotion_second')->findOrFail($promotion->id);

        $second->beginTransaction();

        expect(app(DeletePromotion::class)->handle($selected))->toBeTrue()
            ->and($second->table('promotions')->where('id', $promotion->id)->exists())->toBeFalse()
            ->and($second->table('promotionables')->where('promotion_id', $promotion->id)->exists())->toBeFalse()
            ->and($first->table('promotions')->where('id', $promotion->id)->exists())->toBeTrue()
            ->and($first->table('promotionables')->where('promotion_id', $promotion->id)->exists())->toBeTrue();

        $second->rollBack();

        expect($second->table('promotions')->where('id', $promotion->id)->exists())->toBeTrue()
            ->and($second->table('promotionables')->where('promotion_id', $promotion->id)->count())->toBe(1);

        expect($selected->exists)->toBeFalse();
        $selected = Promotion::on('promotion_second')->findOrFail($promotion->id);
        config()->set('promotions.owner.enabled', true);

        expect(fn () => app(DeletePromotion::class)->handle($selected))->toThrow(AuthorizationException::class)
            ->and($first->table('promotions')->where('id', $promotion->id)->exists())->toBeTrue();
    });
});

it('rejects a deletion batch spanning different connections before mutating records', function (): void {
    withPromotionTargetConnections(function (Connection $first, Connection $second): void {
        $promotion = Promotion::factory()->automatic()->create();
        $other = Promotion::factory()->automatic()->create();
        $selected = Promotion::on('promotion_second')->findOrFail($other->id);

        expect(fn () => app(DeletePromotion::class)->handleMany(new Collection([$promotion, $selected])))
            ->toThrow(InvalidArgumentException::class)
            ->and($first->table('promotions')->where('id', $promotion->id)->exists())->toBeTrue()
            ->and($second->table('promotions')->where('id', $other->id)->exists())->toBeTrue();
    });
});
