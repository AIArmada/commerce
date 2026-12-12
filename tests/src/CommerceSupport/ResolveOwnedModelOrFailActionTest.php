<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Actions\ResolveOwnedModelOrFailAction;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Traits\HasOwner;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    config()->set('commerce-support.owner.enabled', true);

    Schema::dropIfExists('resolve_owned_model_action_fixtures');
    Schema::create('resolve_owned_model_action_fixtures', function (Blueprint $table): void {
        $table->id();
        $table->nullableMorphs('owner');
        $table->string('label');
        $table->timestamps();
    });
});

it('resolves only the matching owner record', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Owner A',
        'email' => 'owner-a-resolve-owned-action@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'Owner B',
        'email' => 'owner-b-resolve-owned-cross@example.com',
        'password' => 'secret',
    ]);

    $ownerRecord = OwnerContext::withOwner($ownerA, fn () => ResolveOwnedModelFixture::query()->create([
        'label' => 'owner-a',
    ]));

    $resolved = ResolveOwnedModelOrFailAction::run(
        modelClass: ResolveOwnedModelFixture::class,
        id: (string) $ownerRecord->getKey(),
        owner: $ownerA,
    );

    expect($resolved->getKey())->toBe($ownerRecord->getKey())
        ->and($resolved->label)->toBe('owner-a');

    expect(fn () => ResolveOwnedModelOrFailAction::run(
        modelClass: ResolveOwnedModelFixture::class,
        id: (string) $ownerRecord->getKey(),
        owner: $ownerB,
    ))->toThrow(AuthorizationException::class);
});

final class ResolveOwnedModelFixture extends Model
{
    use HasOwner;

    protected $guarded = [];

    public function getTable(): string
    {
        return 'resolve_owned_model_action_fixtures';
    }
}

it('locks duplicate owner record ids without weakening missing record rejection', function (): void {
    $owner = User::factory()->create();
    OwnerContext::withOwner($owner, function (): void {
        $record = ResolveOwnedModelFixture::query()->create(['label' => 'duplicate']);
        $id = (string) $record->getKey();
        $action = app(ResolveOwnedModelOrFailAction::class);

        $record->getConnection()->transaction(function () use ($action, $id): void {
            $action->lockAll(ResolveOwnedModelFixture::class, [$id, $id]);
            expect(fn () => $action->lockAll(ResolveOwnedModelFixture::class, [$id, $id, '99999999']))
                ->toThrow(AuthorizationException::class);
        });

        expect($record->refresh()->label)->toBe('duplicate');
    });
});
