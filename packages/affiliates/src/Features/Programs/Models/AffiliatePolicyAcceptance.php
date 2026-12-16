<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Models;

use AIArmada\Affiliates\Models\Concerns\ScopesByProgramOwner;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property string $id
 * @property string $program_id
 * @property string $policy_version_id
 * @property string $affiliate_id
 * @property string $accepted_by_type
 * @property string $accepted_by_id
 * @property CarbonImmutable $accepted_at
 * @property string|null $acceptance_source
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AffiliatePolicyAcceptance extends Model
{
    use HasUuids;
    use ScopesByProgramOwner;

    protected $fillable = [
        'program_id',
        'policy_version_id',
        'affiliate_id',
        'accepted_by_type',
        'accepted_by_id',
        'accepted_at',
        'acceptance_source',
        'metadata',
    ];

    protected $casts = [
        'accepted_at' => 'immutable_datetime',
        'metadata' => 'array',
    ];

    public function getTable(): string
    {
        return config('affiliates.database.tables.policy_acceptances', 'affiliate_policy_acceptances');
    }

    protected static function booted(): void
    {
        static::updating(function (self $acceptance): void {
            if ($acceptance->isDirty(['program_id', 'policy_version_id', 'affiliate_id', 'accepted_by_type', 'accepted_by_id', 'accepted_at'])) {
                throw new LogicException('Program policy acceptance is immutable.');
            }
        });

        static::deleting(function (self $acceptance): void {
            throw new LogicException('Program policy acceptances cannot be deleted.');
        });
    }
}
