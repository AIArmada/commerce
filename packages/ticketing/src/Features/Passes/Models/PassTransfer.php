<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Ticketing\Database\Factories\PassTransferFactory;
use AIArmada\Ticketing\Support\TicketingOwnerGuard;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $pass_id
 * @property string|null $from_holder_id
 * @property string|null $to_holder_id
 * @property string|null $reason
 * @property string|null $transferred_by_type
 * @property string|null $transferred_by_id
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Pass $pass
 * @property-read PassHolder|null $fromHolder
 * @property-read PassHolder|null $toHolder
 */
final class PassTransfer extends Model
{
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'ticketing.owner';

    protected static function newFactory(): PassTransferFactory
    {
        return PassTransferFactory::new();
    }

    protected static function booted(): void
    {
        static::saving(function (self $transfer): void {
            TicketingOwnerGuard::assertRelations($transfer, [
                ['name' => 'pass', 'relation' => $transfer->pass(), 'required' => true],
                ['name' => 'fromHolder', 'relation' => $transfer->fromHolder()],
                ['name' => 'toHolder', 'relation' => $transfer->toHolder()],
            ]);
        });
    }

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'ticket_pass_transfers';

    protected $fillable = [
        'pass_id',
        'from_holder_id',
        'to_holder_id',
        'reason',
        'transferred_by_type',
        'transferred_by_id',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Pass, $this>
     */
    public function pass(): BelongsTo
    {
        return $this->belongsTo(Pass::class);
    }

    /**
     * @return BelongsTo<PassHolder, $this>
     */
    public function fromHolder(): BelongsTo
    {
        return $this->belongsTo(PassHolder::class, 'from_holder_id');
    }

    /**
     * @return BelongsTo<PassHolder, $this>
     */
    public function toHolder(): BelongsTo
    {
        return $this->belongsTo(PassHolder::class, 'to_holder_id');
    }
}
