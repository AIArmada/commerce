<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashier\Resources\UnifiedSubscriptionResource;

use AIArmada\Cashier\Support\GatewayDetector;
use AIArmada\Cashier\Support\SubscriptionStatus;
use AIArmada\Cashier\Support\UnifiedSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * In-memory Eloquent record used by Filament's table and URL seams.
 *
 * The unified subscription is a cross-gateway DTO, so it cannot be persisted
 * as a model. Filament v5 expects Eloquent records for table row handling and
 * record URLs; this wrapper carries the serializable fields while the owning
 * page always re-resolves the authority from gateway + ID.
 *
 * @property string $id
 * @property string $gateway
 * @property string $userId
 * @property string $type
 * @property string $planId
 * @property int $amount
 * @property string $currency
 * @property int $quantity
 * @property SubscriptionStatus $status
 * @property CarbonImmutable|null $trialEndsAt
 * @property CarbonImmutable|null $endsAt
 * @property CarbonImmutable|null $nextBillingDate
 * @property CarbonImmutable $createdAt
 */
final class UnifiedSubscriptionRecord extends Model
{
    /** @var list<string> */
    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $primaryKey = 'id';

    protected $table = 'unified_subscriptions';

    public ?UnifiedSubscription $subscription = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'quantity' => 'integer',
            'status' => SubscriptionStatus::class,
            'trialEndsAt' => 'immutable_datetime',
            'endsAt' => 'immutable_datetime',
            'nextBillingDate' => 'immutable_datetime',
            'createdAt' => 'immutable_datetime',
        ];
    }

    public static function fromUnified(UnifiedSubscription $subscription): self
    {
        $attributes = $subscription->original->getAttributes();

        $record = new self;
        $record->subscription = $subscription;
        $record->forceFill([
            'id' => $subscription->id,
            'gateway' => $subscription->gateway,
            'userId' => $subscription->userId,
            'type' => $subscription->type,
            'planId' => $subscription->planId,
            'amount' => $subscription->amount,
            'currency' => $subscription->currency,
            'quantity' => $subscription->quantity,
            'status' => $subscription->status,
            'trialEndsAt' => $subscription->trialEndsAt,
            'endsAt' => $subscription->endsAt,
            'nextBillingDate' => $subscription->nextBillingDate,
            'createdAt' => $subscription->createdAt,
            'billable_type' => $attributes['billable_type'] ?? null,
            'billable_id' => $attributes['billable_id'] ?? $attributes['user_id'] ?? null,
            'user_id' => $attributes['user_id'] ?? ($subscription->userId !== '' ? $subscription->userId : null),
        ]);

        $record->syncOriginal();

        return $record;
    }

    public function getKey()
    {
        return $this->gateway . '-' . $this->id;
    }

    public function getRouteKey()
    {
        return $this->getKey();
    }

    public function formattedAmount(): string
    {
        return $this->subscription?->formattedAmount()
            ?? (string) $this->getAttribute('amount');
    }

    /**
     * @return array{label: string, icon: string, color: string, dashboard_url: string}
     */
    public function gatewayConfig(): array
    {
        return app(GatewayDetector::class)->getGatewayConfig((string) $this->gateway);
    }

    public function externalDashboardUrl(): string
    {
        return $this->subscription?->externalDashboardUrl() ?? '';
    }
}
