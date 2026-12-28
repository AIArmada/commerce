<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Moderation\Actions\BlockEntityAction;
use AIArmada\Moderation\Actions\RecordModerationAction;
use AIArmada\Moderation\Enums\BlockReason;
use AIArmada\Moderation\Enums\ModerationActionType;
use AIArmada\Moderation\Models\Block;
use AIArmada\Moderation\Models\ModerationAction;
use AIArmada\Moderation\Traits\HasBlocks;
use AIArmada\Moderation\Traits\HasModerationActions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

final class NonUuidModerationTarget extends Model
{
    use HasBlocks;
    use HasModerationActions;

    protected $table = 'non_uuid_moderation_targets';

    protected $fillable = ['name'];
}

final class NonUuidModerationActor extends Model
{
    protected $table = 'non_uuid_moderation_actors';

    protected $fillable = ['name'];
}

beforeEach(function (): void {
    Schema::dropIfExists('non_uuid_moderation_targets');
    Schema::dropIfExists('non_uuid_moderation_actors');

    Schema::create('non_uuid_moderation_targets', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });

    Schema::create('non_uuid_moderation_actors', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });

    config()->set('moderation.owner.enabled', false);
    config()->set('moderation.actors.allowed_types', []);

    $this->target = NonUuidModerationTarget::create(['name' => 'Integer Target']);
    $this->actor = NonUuidModerationActor::create(['name' => 'Integer Actor']);
    $this->user = User::factory()->create();
});

afterEach(function (): void {
    Schema::dropIfExists('non_uuid_moderation_targets');
    Schema::dropIfExists('non_uuid_moderation_actors');
});

test('rejects non-UUID moderation targets and actors before querying', function (): void {
    expect(fn () => $this->target->block(reason: BlockReason::Spam->value))
        ->toThrow(ModelNotFoundException::class)
        ->and(fn () => $this->target->recordModerationAction(ModerationActionType::Warn, 'Review'))
        ->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(BlockEntityAction::class)->execute($this->user, blockedBy: $this->actor))
        ->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(RecordModerationAction::class)->execute($this->user, ModerationActionType::Warn, 'Review', actionedBy: $this->actor))
        ->toThrow(ModelNotFoundException::class);

    expect(Block::query()->count())->toBe(0)
        ->and(ModerationAction::query()->count())->toBe(0);
});
