<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $tracked_property_id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $subject_hash
 * @property string|null $token_hash
 * @property string $status
 * @property list<string> $purposes
 * @property CarbonImmutable $decided_at
 * @property CarbonImmutable|null $expires_at
 */
final class SignalConsent extends Model
{
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected $table = 'signal_consents';

    protected static string $ownerScopeConfigKey = 'signals.owner';

    protected $fillable = [
        'tracked_property_id',
        'owner_type',
        'owner_id',
        'subject_hash',
        'token_hash',
        'status',
        'purposes',
        'decided_at',
        'expires_at',
    ];

    protected $hidden = ['subject_hash', 'token_hash'];

    protected $casts = [
        'purposes' => 'array',
        'decided_at' => 'immutable_datetime',
        'expires_at' => 'immutable_datetime',
    ];

    public function getTable(): string
    {
        return config('signals.database.tables.consents', config('signals.database.table_prefix', 'signal_') . 'consents');
    }

    public function revision(): ?string
    {
        return $this->token_hash === null ? null : hash('sha256', 'signals-browser-revision:' . $this->token_hash);
    }

    public function allows(string $purpose, CarbonImmutable $now): bool
    {
        return $this->status === 'granted'
            && $this->expires_at !== null
            && $this->expires_at->greaterThan($now)
            && in_array('analytics', $this->purposes, true)
            && in_array($purpose, $this->purposes, true);
    }
}
