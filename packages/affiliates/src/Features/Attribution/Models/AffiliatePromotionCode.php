<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Models;

use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationReader;
use AIArmada\Affiliates\Features\Programs\Api\TrackingProgramGuard;
use AIArmada\Affiliates\Models\Concerns\ScopesByAffiliateOwner;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property string $id
 * @property string $affiliate_id
 * @property string $program_id
 * @property string|null $participation_grant_id
 * @property string $scope_reference
 * @property string $code
 * @property bool $single_use
 * @property string|null $claimed_event_key
 * @property string|null $claimed_redemption_key
 * @property array{revenue_minor: int, currency: string, occurred_at: string, redeemed_at: string, evidence_reference: string}|null $claimed_terms
 * @property string|null $posting_key
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property CarbonImmutable|null $revoked_at
 */
final class AffiliatePromotionCode extends Model
{
    use HasUuids;
    use ScopesByAffiliateOwner;

    protected $attributes = ['single_use' => false];

    protected $fillable = ['affiliate_id', 'program_id', 'scope_reference', 'code', 'starts_at', 'ends_at', 'revoked_at', 'single_use'];

    public function getTable(): string
    {
        return config('affiliates.database.tables.promotion_codes', 'affiliate_promotion_codes');
    }

    protected static function booted(): void
    {
        static::creating(function (self $code): void {
            if ($code->participation_grant_id !== null) {
                $eligible = app(ProgramParticipationReader::class)->lockIssued($code->participation_grant_id, $code->affiliate_id, $code->program_id, CarbonImmutable::now(), spl_object_id($code->getConnection()));

                if ($eligible->scope->scopeReference !== $code->scope_reference) {
                    throw new LogicException('Promotion code scope does not match its issuing grant.');
                }

                return;
            }

            app(TrackingProgramGuard::class)->assertReference($code->program_id, spl_object_id($code->getConnection()));
        });

        static::updating(function (self $code): void {
            if ($code->isDirty(['affiliate_id', 'program_id', 'participation_grant_id', 'scope_reference', 'code', 'starts_at', 'ends_at', 'single_use'])
                || ($code->getOriginal('revoked_at') !== null && $code->isDirty('revoked_at'))
                || ($code->getOriginal('claimed_event_key') !== null && $code->isDirty(['claimed_event_key', 'claimed_redemption_key', 'claimed_terms']))
                || ($code->getOriginal('posting_key') !== null && $code->isDirty('posting_key'))) {
                throw new LogicException('An issued promotion code and its revocation are immutable.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'single_use' => 'boolean',
            'claimed_terms' => 'array',
            'created_at' => 'immutable_datetime',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    public function isActiveAt(CarbonImmutable $at): bool
    {
        return $this->created_at->startOfSecond()->lte($at)
            && $this->revoked_at === null
            && (! $this->single_use || $this->claimed_event_key === null)
            && ($this->starts_at === null || $this->starts_at->lte($at))
            && ($this->ends_at === null || $this->ends_at->gte($at));
    }
}
