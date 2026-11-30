<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Aggregate\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Communications\Enums\RecipientRole;
use AIArmada\Communications\Models\Communication;
use AIArmada\Communications\Runtime\DeliveryRelationModels;
use Eloquent;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $communication_id
 * @property string|null $recipient_type
 * @property string|null $recipient_id
 * @property RecipientRole $role
 * @property string|null $external_key
 * @property string|null $display_name
 * @property string|null $locale
 * @property string|null $timezone
 * @property array<string, mixed>|null $snapshot
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Communication $communication
 * @property-read Model|Eloquent $recipient
 * @property-read Collection<int, RelatedCommunicationDelivery> $deliveries
 * @property-read Collection<int, CommunicationContent> $contents
 * @property-read Model|Eloquent $owner
 *
 * @phpstan-type RelatedCommunicationDelivery \AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery
 */
final class CommunicationRecipient extends Model
{
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected $fillable = [
        'communication_id',
        'recipient_id',
        'role',
        'external_key',
        'display_name',
        'locale',
        'timezone',
        'snapshot',
        'metadata',
    ];

    protected static string $ownerScopeConfigKey = 'communications.features.owner';

    public function getTable(): string
    {
        return config('communications.database.tables.recipients', 'communication_recipients');
    }

    protected function casts(): array
    {
        return [
            'role' => RecipientRole::class,
            'snapshot' => 'array',
            'metadata' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Communication, $this>
     */
    public function communication(): BelongsTo
    {
        return $this->belongsTo(Communication::class, 'communication_id');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function recipient(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return HasMany<RelatedCommunicationDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(app(DeliveryRelationModels::class)->delivery(), 'recipient_id');
    }

    /**
     * @return HasMany<CommunicationContent, $this>
     */
    public function contents(): HasMany
    {
        return $this->hasMany(CommunicationContent::class, 'recipient_id');
    }
}
