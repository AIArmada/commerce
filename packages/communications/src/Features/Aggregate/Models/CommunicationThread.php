<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Aggregate\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Communications\Enums\ThreadStatus;
use AIArmada\Communications\Features\Aggregate\Actions\DeleteCommunicationThreadAction;
use AIArmada\Communications\Models\Communication;
use Carbon\CarbonImmutable;
use Eloquent;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property string|null $external_thread_id
 * @property string $channel
 * @property string|null $title
 * @property ThreadStatus $status
 * @property CarbonImmutable|null $opened_at
 * @property CarbonImmutable|null $last_communication_at
 * @property CarbonImmutable|null $closed_at
 * @property CarbonImmutable|null $archived_at
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model|Eloquent $subject
 * @property-read Collection<int, Communication> $communications
 * @property-read Model|Eloquent $owner
 */
final class CommunicationThread extends Model
{
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected $table = 'communication_threads';

    protected $fillable = [
        'subject_id',
        'external_thread_id',
        'channel',
        'title',
        'opened_at',
        'last_communication_at',
        'closed_at',
        'archived_at',
        'metadata',
    ];

    protected static string $ownerScopeConfigKey = 'communications.owner';

    protected function casts(): array
    {
        return [
            'status' => ThreadStatus::class,
            'opened_at' => 'immutable_datetime',
            'last_communication_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return HasMany<Communication, $this>
     */
    public function communications(): HasMany
    {
        return $this->hasMany(Communication::class, 'thread_id');
    }

    public function delete(): ?bool
    {
        $rejected = new RuntimeException('Model deletion was rejected.');

        try {
            return $this->getConnection()->transaction(function () use ($rejected): ?bool {
                $deleted = parent::delete();

                if ($deleted === false) {
                    throw $rejected;
                }

                return $deleted;
            });
        } catch (RuntimeException $exception) {
            if ($exception === $rejected) {
                return false;
            }

            throw $exception;
        }
    }

    protected static function booted(): void
    {
        static::deleting(function (CommunicationThread $thread): void {
            app(DeleteCommunicationThreadAction::class)->deleteDependents($thread);
        });
    }
}
