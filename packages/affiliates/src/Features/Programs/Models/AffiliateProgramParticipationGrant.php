<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Models;

use AIArmada\Affiliates\Models\Concerns\ScopesByProgramOwner;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $program_id
 * @property string $program_owner_type
 * @property string $program_owner_id
 * @property string $affiliate_id
 * @property string $affiliate_owner_type
 * @property string $affiliate_owner_id
 * @property string $scope_reference
 * @property string $agreement_reference
 * @property string $operator_reference
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $created_at
 */
final class AffiliateProgramParticipationGrant extends Model
{
    use HasUuids;
    use ScopesByProgramOwner;

    protected $fillable = [
        'program_id',
        'program_owner_type',
        'program_owner_id',
        'affiliate_id',
        'affiliate_owner_type',
        'affiliate_owner_id',
        'scope_reference',
        'agreement_reference',
        'operator_reference',
        'expires_at',
        'revoked_at',
    ];

    protected $casts = [
        'expires_at' => 'immutable_datetime',
        'revoked_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
    ];

    public function getTable(): string
    {
        return config('affiliates.database.tables.program_participation_grants', 'affiliate_program_participation_grants');
    }

    protected static function booted(): void
    {
        static::updating(function (self $grant): void {
            if ($grant->isDirty(['program_id', 'program_owner_type', 'program_owner_id', 'affiliate_id', 'affiliate_owner_type', 'affiliate_owner_id', 'scope_reference', 'agreement_reference', 'operator_reference', 'expires_at', 'created_at'])
                || ($grant->getOriginal('revoked_at') !== null && $grant->isDirty('revoked_at'))) {
                throw new AuthorizationException('Program participation grant identity and terminal revocation are immutable.');
            }
        });

        static::deleting(function (): never {
            throw new AuthorizationException('Program participation grant history cannot be deleted.');
        });
    }
}
