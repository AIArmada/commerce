<?php

declare(strict_types=1);

namespace AIArmada\Orders\Models;

use AIArmada\Addressing\Contracts\AddressAttachmentWriter;
use AIArmada\Addressing\Features\AddressLifecycle\Api\AddressAdminApi;
use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\CommerceSupport\Traits\FormatsMoney;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeKey;
use AIArmada\Orders\Concerns\HasStates;
use AIArmada\Orders\Database\Factories\OrderFactory;
use AIArmada\Orders\Runtime\OrderDeletion;
use AIArmada\Orders\States\OrderStatus;
use AIArmada\Orders\Support\UsesOrdersConnection;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * @property string $id
 * @property string $order_number
 * @property string|null $invoice_number
 * @property string|null $intake_source
 * @property string|null $intake_id
 * @property OrderStatus $status
 * @property string|null $customer_id
 * @property string|null $customer_type
 * @property string|null $owner_id
 * @property string|null $owner_type
 * @property int $subtotal
 * @property int $discount_total
 * @property int $shipping_total
 * @property int $tax_total
 * @property int $grand_total
 * @property int $paid_total
 * @property int $refunded_total
 * @property int $pending_refunded_total
 * @property string $currency
 * @property string|null $notes
 * @property string|null $internal_notes
 * @property array<string, mixed>|null $metadata
 * @property CarbonInterface|null $paid_at
 * @property CarbonInterface|null $shipped_at
 * @property CarbonInterface|null $delivered_at
 * @property CarbonInterface|null $canceled_at
 * @property CarbonInterface|null $payment_failed_at
 * @property CarbonInterface|null $held_at
 * @property CarbonInterface|null $flagged_at
 * @property CarbonInterface|null $returned_at
 * @property CarbonInterface|null $refunded_at
 * @property CarbonInterface|null $completed_at
 * @property string|null $cancellation_reason
 * @property CarbonInterface $created_at
 * @property CarbonInterface $updated_at
 * @property-read Collection<int, OrderItem> $items
 * @property-read Collection<int, Model> $addresses
 * @property-read Collection<int, OrderPayment> $payments
 * @property-read Collection<int, OrderRefund> $refunds
 * @property-read Collection<int, OrderNote> $orderNotes
 */
final class Order extends Model implements Auditable
{
    use FormatsMoney;
    use HasCommerceAudit {
        getAuditThreshold as protected getAuditThresholdFromTrait;
        readyForAuditing as protected readyForAuditingFromTrait;
    }

    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    use HasOwner {
        scopeForOwner as baseScopeForOwner;
    }
    use HasOwnerScopeConfig;
    use HasOwnerScopeKey;
    use HasStates;
    use HasUuids;
    use LogsCommerceActivity;
    use Notifiable;
    use UsesOrdersConnection;

    private bool $allowUnsafeDelete = false;

    protected static string $ownerScopeConfigKey = 'orders.owner';

    public const ADDRESS_CONTACT_METADATA_KEY = 'order_contact';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'order_number',
        'intake_source',
        'intake_id',
        'status',
        'customer_id',
        'customer_type',
        'subtotal',
        'discount_total',
        'shipping_total',
        'tax_total',
        'grand_total',
        'currency',
        'notes',
        'internal_notes',
        'metadata',
        'paid_at',
        'shipped_at',
        'delivered_at',
        'canceled_at',
        'payment_failed_at',
        'held_at',
        'flagged_at',
        'returned_at',
        'refunded_at',
        'completed_at',
        'cancellation_reason',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'subtotal' => 0,
        'discount_total' => 0,
        'shipping_total' => 0,
        'tax_total' => 0,
        'grand_total' => 0,
        'paid_total' => 0,
        'refunded_total' => 0,
        'pending_refunded_total' => 0,
        'currency' => 'MYR',
    ];

    public static function generateOrderNumber(): string
    {
        $config = config('orders.order_number');
        $prefix = $config['prefix'] ?? 'ORD';
        $separator = $config['separator'] ?? '-';
        $length = $config['length'] ?? 8;
        $useDate = $config['use_date'] ?? true;
        $dateFormat = $config['date_format'] ?? 'Ymd';

        $parts = [$prefix];

        if ($useDate) {
            $parts[] = CarbonImmutable::now()->format($dateFormat);
        }

        $parts[] = mb_strtoupper(Str::random($length));

        return implode($separator, $parts);
    }

    protected $table = 'orders';

    /**
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function scopeForOwner(Builder $query, Model | string | null $owner = OwnerContext::CURRENT, bool $includeGlobal = false): Builder
    {
        /** @var Builder<Order> $scoped */
        $scoped = $this->baseScopeForOwner($query, $owner, $includeGlobal);

        return $scoped;
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * @return HasMany<OrderPayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(OrderPayment::class);
    }

    /**
     * @return HasMany<OrderRefund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(OrderRefund::class);
    }

    /**
     * @return HasMany<OrderNote, $this>
     */
    public function orderNotes(): HasMany
    {
        return $this->hasMany(OrderNote::class)->orderBy('created_at', 'desc');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function customer(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return MorphMany<Model, $this> */
    public function addressAttachments(): MorphMany
    {
        $addressableClass = ModelClassGuard::assertModelClass(app(AddressAdminApi::class)->addressableModelClass());

        return $this->morphMany($addressableClass, 'addressable')
            ->whereHas('address');
    }

    /** @return MorphToMany<Model, $this> */
    public function addresses(): MorphToMany
    {
        $addressAdmin = app(AddressAdminApi::class);
        $pivotTable = 'addressables';
        $addressableClass = ModelClassGuard::assertModelClass($addressAdmin->addressableModelClass());

        if (! is_a($addressableClass, Pivot::class, true)) {
            throw new LogicException('Api addressable model class must be an Eloquent pivot class-string.');
        }

        $relation = $this->morphToMany(
            ModelClassGuard::assertModelClass($addressAdmin->addressModelClass()),
            'addressable',
            'addressables',
        )
            ->using($addressableClass)
            ->withPivot(['id', 'type', 'label', 'is_primary', 'valid_from', 'valid_until', 'owner_type', 'owner_id'])
            ->withTimestamps()
            ->orderBy("{$pivotTable}.is_primary", 'desc')
            ->orderBy("{$pivotTable}.created_at", 'desc');

        return $this->constrainAddressableOwner($relation);
    }

    public function primaryAddress(?string $type = null): ?Model
    {
        $pivotTable = 'addressables';
        $query = $this->validAddressQuery(
            $this->addresses()->where("{$pivotTable}.is_primary", true),
        );

        if ($type !== null) {
            $query->where("{$pivotTable}.type", $type);
        }

        return $query->first();
    }

    /** @return Collection<int, Model> */
    public function addressesOfType(string $type): Collection
    {
        return $this->validAddressQuery(
            $this->addresses()->where(
                'addressables' . '.type',
                $type,
            ),
        )->get();
    }

    public function attachAddress(Model $address, string $type = 'primary', bool $isPrimary = false, ?string $label = null): Model
    {
        $id = app(AddressAttachmentWriter::class)->attach(
            (string) $address->getKey(),
            $this->getMorphClass(),
            (string) $this->getKey(),
            $type,
            $isPrimary,
            $label,
        );

        $this->unsetRelation('addresses');
        $this->unsetRelation('addressAttachments');

        $addressableClass = ModelClassGuard::assertModelClass(app(AddressAdminApi::class)->addressableModelClass());

        return $addressableClass::query()->findOrFail($id);
    }

    public function setPrimaryAddress(Model $address, string $type = 'primary'): Model
    {
        $id = app(AddressAttachmentWriter::class)->setPrimary(
            (string) $address->getKey(),
            $this->getMorphClass(),
            (string) $this->getKey(),
            $type,
        );

        $this->unsetRelation('addresses');
        $this->unsetRelation('addressAttachments');

        $addressableClass = ModelClassGuard::assertModelClass(app(AddressAdminApi::class)->addressableModelClass());

        return $addressableClass::query()->findOrFail($id);
    }

    /** @return MorphToMany<Model, $this> */
    private function constrainAddressableOwner(MorphToMany $relation): MorphToMany
    {
        $addressAdmin = app(AddressAdminApi::class);
        $config = OwnerScopeConfigFactory::forModelClass(ModelClassGuard::assertModelClass($addressAdmin->addressableModelClass()));

        if (! $config->enabled) {
            return $relation;
        }

        $owner = OwnerContext::resolve();

        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            sprintf('%s requires an owner context or explicit global context.', $addressAdmin->addressModelClass()),
        );

        $ownerTypeColumn = $relation->getTable() . '.' . $config->ownerTypeColumn;
        $ownerIdColumn = $relation->getTable() . '.' . $config->ownerIdColumn;

        if ($owner === null) {
            $relation->whereNull($ownerTypeColumn)->whereNull($ownerIdColumn);

            return $relation;
        }

        $includeGlobal = $config->includeGlobal && ! OwnerScopeOverride::suppressIncludeGlobal();

        $relation->where(function (Builder $query) use ($owner, $includeGlobal, $ownerIdColumn, $ownerTypeColumn): void {
            $query->where($ownerTypeColumn, $owner->getMorphClass())
                ->where($ownerIdColumn, $owner->getKey());

            if ($includeGlobal) {
                $query->orWhere(function (Builder $inner) use ($ownerIdColumn, $ownerTypeColumn): void {
                    $inner->whereNull($ownerTypeColumn)->whereNull($ownerIdColumn);
                });
            }
        });

        return $relation;
    }

    /**
     * @template TQuery of Builder<Model>|MorphToMany<Model, *>
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    private function validAddressQuery(Builder | MorphToMany $query): Builder | MorphToMany
    {
        $now = CarbonImmutable::now();

        $query
            ->where(function (Builder $q) use ($now): void {
                $pivotTable = 'addressables';
                $q->whereNull("{$pivotTable}.valid_from")
                    ->orWhere("{$pivotTable}.valid_from", '<=', $now);
            })
            ->where(function (Builder $q) use ($now): void {
                $pivotTable = 'addressables';
                $q->whereNull("{$pivotTable}.valid_until")
                    ->orWhere("{$pivotTable}.valid_until", '>=', $now);
            });

        return $query;
    }

    public function isPaid(): bool
    {
        return $this->paid_at !== null;
    }

    public function isShipped(): bool
    {
        return $this->shipped_at !== null;
    }

    public function isDelivered(): bool
    {
        return $this->delivered_at !== null;
    }

    public function isCanceled(): bool
    {
        return $this->canceled_at !== null;
    }

    public function isOnHold(): bool
    {
        return $this->held_at !== null;
    }

    public function isFlaggedAsFraud(): bool
    {
        return $this->flagged_at !== null;
    }

    public function isReturned(): bool
    {
        return $this->returned_at !== null;
    }

    public function canBeCanceled(): bool
    {
        return $this->status->canCancel();
    }

    public function canBeRefunded(): bool
    {
        return $this->status->canRefund();
    }

    public function canBeModified(): bool
    {
        return $this->status->canModify();
    }

    public function isFinal(): bool
    {
        return $this->status->isFinal();
    }

    public function delete(bool $force = false): ?bool
    {
        $previous = $this->allowUnsafeDelete;
        $this->allowUnsafeDelete = $force;

        try {
            return app(OrderDeletion::class)->execute($this, $force, parent::delete(...));
        } finally {
            $this->allowUnsafeDelete = $previous;
        }
    }

    public function getFormattedSubtotal(): string
    {
        return $this->formatMoney($this->subtotal);
    }

    public function getFormattedDiscountTotal(): string
    {
        return $this->formatMoney($this->discount_total);
    }

    public function getFormattedShippingTotal(): string
    {
        return $this->formatMoney($this->shipping_total);
    }

    public function getFormattedTaxTotal(): string
    {
        return $this->formatMoney($this->tax_total);
    }

    public function getIncludedTaxTotal(): int
    {
        return max(0, (int) data_get($this->metadata, 'tax_data.included_total', 0));
    }

    public function getFormattedIncludedTaxTotal(): string
    {
        return $this->formatMoney($this->getIncludedTaxTotal());
    }

    public function getFormattedGrandTotal(): string
    {
        return $this->formatMoney($this->grand_total);
    }

    public function getTotalPaid(): int
    {
        return (int) $this->paid_total;
    }

    public function getTotalRefunded(): int
    {
        return (int) $this->refunded_total;
    }

    public function getTotalPendingRefunded(): int
    {
        return (int) $this->pending_refunded_total;
    }

    public function getRemainingRefundable(): int
    {
        return max(0, max(0, $this->getTotalPaid() - $this->getTotalRefunded()) - $this->getTotalPendingRefunded());
    }

    public function getBalanceDue(): int
    {
        return max(0, $this->grand_total - $this->getTotalPaid());
    }

    public function isFullyPaid(): bool
    {
        return $this->getBalanceDue() === 0;
    }

    public function getItemCount(): int
    {
        return (int) $this->items()->sum('quantity');
    }

    public function getAuditThreshold(): int
    {
        return (int) config('orders.audit.threshold', $this->getAuditThresholdFromTrait());
    }

    public function readyForAuditing(): bool
    {
        if (! (bool) config('orders.audit.enabled', true)) {
            return false;
        }

        return $this->readyForAuditingFromTrait();
    }

    /**
     * @return array<int, string>
     */
    public function getAuditInclude(): array
    {
        return [
            'status',
            'subtotal',
            'discount_total',
            'shipping_total',
            'tax_total',
            'grand_total',
            'paid_total',
            'refunded_total',
            'pending_refunded_total',
            'paid_at',
            'shipped_at',
            'delivered_at',
            'canceled_at',
            'payment_failed_at',
            'refunded_at',
            'completed_at',
            'cancellation_reason',
        ];
    }

    protected static function newFactory(): OrderFactory
    {
        return OrderFactory::new();
    }

    protected static function booted(): void
    {
        static::saving(function (Order $order): void {
            if (! $order->isDirty('currency')) {
                return;
            }

            $normalized = MoneyFormatter::normalizeCurrency($order->currency);

            $persisted = $order->exists ? $order->getRawOriginal('currency') : null;

            if ($order->exists
                && ($persisted === null || $normalized !== MoneyFormatter::normalizeCurrency((string) $persisted))) {
                throw new InvalidArgumentException('The order accounting currency is immutable after creation.');
            }

            $order->currency = $normalized;
        });

        static::creating(function (Order $order): void {
            if (empty($order->order_number)) {
                $order->order_number = static::generateOrderNumber();
            }

        });

        static::deleting(function (Order $order): void {
            if (! $order->allowUnsafeDelete && ($order->isPaid() || $order->getTotalPaid() > 0 || $order->isFinal())) {
                throw new LogicException('Paid or final orders must be cancelled or refunded instead of deleted. Pass force=true only for an explicit administrative retention override.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'subtotal' => 'integer',
            'discount_total' => 'integer',
            'shipping_total' => 'integer',
            'tax_total' => 'integer',
            'grand_total' => 'integer',
            'paid_total' => 'integer',
            'refunded_total' => 'integer',
            'pending_refunded_total' => 'integer',
            'metadata' => 'array',
            'paid_at' => 'immutable_datetime',
            'shipped_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
            'canceled_at' => 'immutable_datetime',
            'payment_failed_at' => 'immutable_datetime',
            'held_at' => 'immutable_datetime',
            'flagged_at' => 'immutable_datetime',
            'returned_at' => 'immutable_datetime',
            'refunded_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return array<string, string>|string|null
     */
    public function routeNotificationForMail(Notification $notification): array | string | null
    {
        $address = OwnerContext::withOwner(
            OwnerContext::fromTypeAndId($this->owner_type, $this->owner_id),
            fn (): ?Model => $this->primaryAddress('billing') ?? $this->primaryAddress('shipping'),
        );

        if ($address === null) {
            return null;
        }

        $metadata = $address->getAttribute('metadata');
        $contact = is_array($metadata)
            && is_array($metadata[static::ADDRESS_CONTACT_METADATA_KEY] ?? null)
            ? $metadata[static::ADDRESS_CONTACT_METADATA_KEY]
            : [];
        $email = $contact['email'] ?? null;

        if (! is_string($email) || $email === '') {
            return null;
        }

        $name = mb_trim(implode(' ', array_filter([
            $contact['first_name'] ?? null,
            $contact['last_name'] ?? null,
        ], static fn (mixed $value): bool => is_string($value) && $value !== '')));

        return $name !== '' ? [$email => $name] : $email;
    }

    /**
     * @return array<int, string>
     */
    protected function getAuditTags(): array
    {
        return ['commerce', 'orders'];
    }
}
