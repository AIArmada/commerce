<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\WebhookDelivery\Models;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Override;
use Spatie\WebhookClient\Models\WebhookCall;

/**
 * @property string|null $url
 * @property string|null $event_type
 * @property string $status
 * @property array<string>|null $events
 * @property array<string, mixed>|null $payload
 * @property array<string, string>|null $headers
 * @property bool $verified
 * @property bool $processed
 * @property int $retry_count
 * @property CarbonImmutable|null $last_retry_at
 * @property string|null $last_error
 * @property float|null $processing_time_ms
 * @property int|null $created_on
 * @property int|null $updated_on
 * @property CarbonImmutable|null $processed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Webhook extends WebhookCall
{
    use HasOwner {
        scopeForOwner as private scopeForOwnerUsingTrait;
    }
    use HasOwnerScopeConfig;

    public const WEBHOOK_NAME = 'chip.webhook';

    protected static string $ownerScopeConfigKey = 'chip.owner';

    public $timestamps = true;

    /**
     * @var list<string>
     */
    protected $hidden = ['payload', 'headers', 'attachments', 'public_key', 'signature'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'url',
        'headers',
        'payload',
        'attachments',
        'exception',
        'title',
        'events',
        'callback',
        'public_key',
        'event_type',
        'signature',
        'verified',
        'processed',
        'failed_at',
        'retry_count',
        'last_retry_at',
        'last_error',
        'processing_time_ms',
        'created_on',
        'updated_on',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'headers' => 'array',
        'payload' => 'array',
        'attachments' => 'array',
        'exception' => 'array',
        'events' => 'array',
        'verified' => 'boolean',
        'processed' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'processed_at' => 'datetime',
        'failed_at' => 'datetime',
        'last_retry_at' => 'datetime',
        'retry_count' => 'integer',
        'processing_time_ms' => 'float',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('chip_webhook_calls', function (Builder $builder): void {
            $builder
                ->where('name', self::WEBHOOK_NAME)
                ->where(fn (Builder $query): Builder => $query->whereNotNull('event_type')->orWhere('status', 'failed'));
        });

        static::creating(function (Webhook $webhook): void {
            $webhook->setAttribute('name', $webhook->getAttribute('name') ?? self::WEBHOOK_NAME);
            $webhook->setAttribute('url', $webhook->getAttribute('url') ?? (string) ($webhook->getAttribute('callback') ?? ''));
        });
    }

    #[Override]
    public function getTable(): string
    {
        return 'webhook_calls';
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    final public function scopeForOwner(Builder $query, Model | string | null $owner = OwnerContext::CURRENT, ?bool $includeGlobal = null): Builder
    {
        if (! OwnerScopeConfigFactory::fromConfig('chip.owner')->enabled) {
            return $query;
        }

        if ($owner === OwnerContext::CURRENT) {
            $owner = OwnerContext::resolve();

            OwnerContext::assertResolvedOrExplicitGlobal(
                $owner,
                sprintf('%s requires an owner context or explicit global context.', static::class),
            );
        }

        $includeGlobal ??= OwnerScopeConfigFactory::fromConfig('chip.owner')->includeGlobal;

        return $this->scopeForOwnerUsingTrait($query, $owner, $includeGlobal);
    }

    public function createdOn(): Attribute
    {
        return Attribute::get(fn (?int $value, array $attributes): ?CarbonImmutable => $this->toTimestamp($attributes['created_on'] ?? null));
    }

    public function updatedOn(): Attribute
    {
        return Attribute::get(fn (?int $value, array $attributes): ?CarbonImmutable => $this->toTimestamp($attributes['updated_on'] ?? null));
    }

    protected function toTimestamp(?int $value): ?CarbonImmutable
    {
        return $value !== null ? CarbonImmutable::createFromTimestampUTC($value) : null;
    }
}
