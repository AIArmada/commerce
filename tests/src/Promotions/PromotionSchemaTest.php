<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\PostgresTestDatabase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Promotions\Actions\DeletePromotion;
use AIArmada\Promotions\Models\Promotion;
use AIArmada\Promotions\PromotionsServiceProvider;
use AIArmada\Promotions\Support\IssuedVoucherTrackingState;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

it('memoizes voucher tracking detection per scope instead of per process', function (): void {
    $this->app->register(PromotionsServiceProvider::class);

    $first = app(IssuedVoucherTrackingState::class);
    $second = app(IssuedVoucherTrackingState::class);

    expect($first)->toBe($second);

    $detected = Promotion::supportsIssuedVoucherTracking();

    expect($first->supported)->toBe($detected);

    app()->forgetScopedInstances();

    expect(app(IssuedVoucherTrackingState::class))->not->toBe($first)
        ->and(app(IssuedVoucherTrackingState::class)->supported)->toBeNull();
});

it('indexes promotionables for reverse lookups', function (): void {
    $indexes = collect(Schema::getIndexes('promotionables'));

    expect($indexes->pluck('name'))->toContain('promotionables_reverse_index');
});

it('constrains promotion codes per owner instead of globally', function (): void {
    $indexes = collect(Schema::getIndexes('promotions'));

    expect($indexes->pluck('name'))->toContain('promotions_owner_code_unique')
        ->and($indexes->where('name', 'promotions_owner_code_unique')->first()['columns'])
        ->toBe(['owner_type', 'owner_id', 'code']);
});

it('cascades promotion target deletion at the database boundary', function (): void {
    $originalConnection = DB::getDefaultConnection();
    $connection = 'promotion-cascade';

    config(['database.connections.' . $connection => PostgresTestDatabase::isolatedConfiguration()]);

    DB::setDefaultConnection($connection);
    Schema::clearResolvedInstance('db.schema');

    try {
        $migrationDirectory = dirname(__DIR__, 3) . '/packages/promotions/database/migrations';

        foreach (glob($migrationDirectory . '/*.php') as $file) {
            (require $file)->up();
        }

        $promotionId = (string) Str::uuid();
        DB::table('promotions')->insert([
            'id' => $promotionId,
            'name' => 'Cascade promotion',
            'discount_value' => 10,
        ]);

        DB::table('promotionables')->insert([
            'promotion_id' => $promotionId,
            'promotionable_type' => 'product',
            'promotionable_id' => (string) Str::uuid(),
        ]);

        expect(DB::table('promotions')->where('id', $promotionId)->delete())->toBe(1)
            ->and(DB::table('promotionables')->where('promotion_id', $promotionId)->exists())->toBeFalse();
    } finally {
        DB::setDefaultConnection($originalConnection);
        Schema::clearResolvedInstance('db.schema');
        DB::purge($connection);
    }
});

it('cleans promotion targets through the deletion action without a database cascade', function (): void {
    config()->set('promotions.owner.enabled', false);
    Schema::table('promotionables', function (Blueprint $table): void {
        $table->dropForeign(['promotion_id']);
    });

    $deleted = Promotion::factory()->automatic()->create();
    $retained = Promotion::factory()->automatic()->create();
    $targetId = (string) Str::uuid();

    DB::table('promotionables')->insert([
        ['promotion_id' => $deleted->id, 'promotionable_type' => 'product', 'promotionable_id' => $targetId],
        ['promotion_id' => $deleted->id, 'promotionable_type' => 'category', 'promotionable_id' => $targetId],
        ['promotion_id' => $retained->id, 'promotionable_type' => 'product', 'promotionable_id' => $targetId],
    ]);

    expect(app(DeletePromotion::class)->handle($deleted))->toBeTrue()
        ->and(Promotion::query()->whereKey($deleted->id)->exists())->toBeFalse()
        ->and(DB::table('promotionables')->where('promotion_id', $deleted->id)->exists())->toBeFalse()
        ->and(DB::table('promotionables')->where('promotion_id', $retained->id)->count())->toBe(1)
        ->and(app(DeletePromotion::class)->handle($deleted))->toBeFalse();
});

it('preserves promotion targets when deletion is cancelled', function (): void {
    config()->set('promotions.owner.enabled', false);
    Schema::table('promotionables', function (Blueprint $table): void {
        $table->dropForeign(['promotion_id']);
    });

    $promotion = Promotion::factory()->automatic()->create();
    DB::table('promotionables')->insert([
        'promotion_id' => $promotion->id,
        'promotionable_type' => 'product',
        'promotionable_id' => (string) Str::uuid(),
    ]);

    Promotion::deleting(static fn (Promotion $record): bool => $record->id !== $promotion->id);

    expect(app(DeletePromotion::class)->handle($promotion))->toBeFalse()
        ->and(Promotion::query()->whereKey($promotion->id)->exists())->toBeTrue()
        ->and(DB::table('promotionables')->where('promotion_id', $promotion->id)->count())->toBe(1);
});

it('rolls back promotion deletion if application target cleanup fails', function (): void {
    config()->set('promotions.owner.enabled', false);
    Schema::table('promotionables', function (Blueprint $table): void {
        $table->dropForeign(['promotion_id']);
    });

    $promotion = Promotion::factory()->automatic()->create();
    DB::table('promotionables')->insert([
        'promotion_id' => $promotion->id,
        'promotionable_type' => 'product',
        'promotionable_id' => (string) Str::uuid(),
    ]);

    config()->set('promotions.database.tables.promotionables', 'missing_promotion_targets');

    try {
        expect(fn () => app(DeletePromotion::class)->handle($promotion))->toThrow(QueryException::class);
    } finally {
        config()->set('promotions.database.tables.promotionables', 'promotionables');
    }

    expect(Promotion::query()->whereKey($promotion->id)->exists())->toBeTrue()
        ->and(DB::table('promotionables')->where('promotion_id', $promotion->id)->count())->toBe(1);
});

it('rejects target attachment through a stale promotion after deletion without a foreign key', function (): void {
    config()->set('promotions.owner.enabled', false);
    Schema::table('promotionables', function (Blueprint $table): void {
        $table->dropForeign(['promotion_id']);
    });

    $promotion = Promotion::factory()->automatic()->create();
    $targetId = (string) Str::uuid();
    $promotion->products()->attach($targetId);

    expect(DB::table('promotionables')->where('promotion_id', $promotion->id)->count())->toBe(1)
        ->and(app(DeletePromotion::class)->handle($promotion))->toBeTrue();

    expect(fn () => $promotion->products()->attach($targetId))->toThrow(ModelNotFoundException::class);

    expect(DB::table('promotionables')->where('promotion_id', $promotion->id)->exists())->toBeFalse();
});

it('rejects cross-owner target writes and overriding the promotion pivot identity', function (): void {
    config()->set('promotions.owner.enabled', true);
    config()->set('promotions.owner.include_global', true);

    $owner = User::factory()->create();
    $owned = OwnerContext::withOwner($owner, fn (): Promotion => Promotion::factory()->automatic()->create());
    $global = OwnerContext::withOwner(null, fn (): Promotion => Promotion::factory()->automatic()->create());
    $targetId = (string) Str::uuid();

    OwnerContext::withOwner($owner, function () use ($owned, $global, $targetId): void {
        expect(fn () => $global->products()->attach($targetId))->toThrow(AuthorizationException::class)
            ->and(fn () => $owned->products()->attach($targetId, ['promotion_id' => $global->id]))
            ->toThrow(AuthorizationException::class);

        $owned->products()->attach($targetId);

        expect(DB::table('promotionables')->where('promotion_id', $owned->id)->count())->toBe(1)
            ->and(DB::table('promotionables')->where('promotion_id', $global->id)->exists())->toBeFalse();

        $owned->products()->detach($targetId);

        expect(DB::table('promotionables')->where('promotion_id', $owned->id)->exists())->toBeFalse();
    });
});

it('cleans targets through direct model deletion even when model events are disabled', function (bool $quiet): void {
    config()->set('promotions.owner.enabled', false);
    Schema::table('promotionables', function (Blueprint $table): void {
        $table->dropForeign(['promotion_id']);
    });

    $promotion = Promotion::factory()->automatic()->create();
    $promotion->products()->attach((string) Str::uuid());

    expect($quiet ? $promotion->deleteQuietly() : $promotion->delete())->toBeTrue()
        ->and(Promotion::query()->whereKey($promotion->id)->exists())->toBeFalse()
        ->and(DB::table('promotionables')->where('promotion_id', $promotion->id)->exists())->toBeFalse();
})->with([
    'normal' => false,
    'quiet' => true,
]);

it('rejects direct quiet deletion of a readable global promotion from a tenant', function (): void {
    config()->set('promotions.owner.enabled', true);
    config()->set('promotions.owner.include_global', true);

    $owner = User::factory()->create();
    $global = OwnerContext::withOwner(null, fn (): Promotion => Promotion::factory()->automatic()->create());

    OwnerContext::withOwner($owner, function () use ($global): void {
        expect(fn () => $global->deleteQuietly())->toThrow(AuthorizationException::class)
            ->and(Promotion::query()->whereKey($global->id)->exists())->toBeTrue();
    });
});

it('rejects deletion after changing the primary key of a persisted promotion', function (): void {
    config()->set('promotions.owner.enabled', false);

    $original = Promotion::factory()->automatic()->create();
    $other = Promotion::factory()->automatic()->create();
    $originalId = $original->id;
    $original->id = $other->id;

    expect(fn () => $original->delete())->toThrow(AuthorizationException::class)
        ->and(Promotion::query()->whereKey($originalId)->exists())->toBeTrue()
        ->and(Promotion::query()->whereKey($other->id)->exists())->toBeTrue();
});

it('rejects bulk promotion deletion that bypasses the model lifecycle', function (): void {
    config()->set('promotions.owner.enabled', false);
    Schema::table('promotionables', function (Blueprint $table): void {
        $table->dropForeign(['promotion_id']);
    });

    $promotion = Promotion::factory()->automatic()->create();
    $promotion->products()->attach((string) Str::uuid());

    expect(fn () => Promotion::query()->whereKey($promotion->id)->delete())->toThrow(LogicException::class)
        ->and(fn () => Promotion::query()->whereKey($promotion->id)->forceDelete())->toThrow(LogicException::class)
        ->and(fn () => Promotion::query()->truncate())->toThrow(LogicException::class)
        ->and(Promotion::query()->whereKey($promotion->id)->exists())->toBeTrue()
        ->and(DB::table('promotionables')->where('promotion_id', $promotion->id)->count())->toBe(1)
        ->and(Promotion::destroy($promotion->id))->toBe(1)
        ->and(DB::table('promotionables')->where('promotion_id', $promotion->id)->exists())->toBeFalse();
});

it('rejects duplicate global promotion codes while allowing automatic promotions', function (): void {
    Promotion::factory()->create(['code' => null]);
    Promotion::factory()->create(['code' => null]);
    Promotion::factory()->create(['code' => 'GLOBAL-UNIQUE-PROMOTION']);

    expect(fn () => Promotion::factory()->create(['code' => 'GLOBAL-UNIQUE-PROMOTION']))->toThrow(QueryException::class);
});
