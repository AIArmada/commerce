<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Queries;

use AIArmada\Affiliates\Features\Attribution\Api\AttributionConversionReader;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionConversionRecord;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionEvidence;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use LogicException;

final readonly class ReadAttributionConversions implements AttributionConversionReader
{
    public function active(?string $attributionId, ?string $cartIdentifier, string $cartInstance, int $connectionIdentity, ?CarbonImmutable $asOf = null): ?AttributionConversionRecord
    {
        $this->assertConnection($connectionIdentity);

        if ($attributionId !== null && ! Str::isUuid($attributionId)) {
            return null;
        }

        $query = AffiliateAttribution::query()->forOwner(includeGlobal: true);

        if ($asOf === null) {
            $query->active();
        } else {
            $query->where(static function (Builder $builder) use ($asOf): void {
                $builder->whereNull('expires_at')->orWhere('expires_at', '>', $asOf);
            });
        }

        if ($attributionId !== null) {
            $query->whereKey($attributionId);
        } else {
            $query->where('cart_identifier', $cartIdentifier)
                ->where('cart_instance', $cartInstance)
                ->latest('last_seen_at')
                ->latest('id');
        }

        $row = $query->first();

        return $row === null ? null : $this->record($row);
    }

    public function frozen(string $id, int $connectionIdentity): AttributionConversionRecord
    {
        $this->assertConnection($connectionIdentity);
        $this->assertId($id);

        return $this->record(AffiliateAttribution::query()->forOwner()->findOrFail($id));
    }

    public function forOutcome(string $id, int $connectionIdentity): AttributionConversionRecord
    {
        $this->assertConnection($connectionIdentity);
        $this->assertId($id);

        $row = OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled
            ? OwnerWriteGuard::findOrFailForOwner(AffiliateAttribution::class, $id)
            : AffiliateAttribution::query()->findOrFail($id);

        return $this->record($row);
    }

    public function lockForOutcome(string $id, int $connectionIdentity): AttributionConversionRecord
    {
        $this->assertConnection($connectionIdentity);
        $this->assertId($id);

        $row = OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled
            ? OwnerWriteGuard::findOrFailForOwner(AffiliateAttribution::class, $id, lockForUpdate: true)
            : AffiliateAttribution::query()->lockForUpdate()->findOrFail($id);

        return $this->record($row);
    }

    public function lockForConversion(string $id, int $connectionIdentity): ?AttributionConversionRecord
    {
        $this->assertConnection($connectionIdentity);

        if (! Str::isUuid($id)) {
            return null;
        }

        $row = AffiliateAttribution::query()->active()->forOwner(includeGlobal: true)
            ->whereKey($id)->lockForUpdate()->first();

        return $row === null ? null : $this->record($row);
    }

    public function forConversion(string $id, int $connectionIdentity): ?AttributionConversionRecord
    {
        $this->assertConnection($connectionIdentity);

        if (! Str::isUuid($id)) {
            return null;
        }

        $row = AffiliateAttribution::query()->forOwner(includeGlobal: true)->whereKey($id)->first();

        return $row === null ? null : $this->record($row);
    }

    public function lockForConversionById(string $id, int $connectionIdentity): ?AttributionConversionRecord
    {
        $this->assertConnection($connectionIdentity);

        if (! Str::isUuid($id)) {
            return null;
        }

        $row = AffiliateAttribution::query()->forOwner(includeGlobal: true)->whereKey($id)->lockForUpdate()->first();

        return $row === null ? null : $this->record($row);
    }

    public function lockFrozen(string $id, int $connectionIdentity): AttributionConversionRecord
    {
        $this->assertConnection($connectionIdentity);
        $this->assertId($id);

        return $this->record(AffiliateAttribution::query()->forOwner()->lockForUpdate()->findOrFail($id));
    }

    public function evidence(string $id, ?string $ownerType, ?string $ownerId, int $connectionIdentity): ?AttributionEvidence
    {
        $this->assertConnection($connectionIdentity);

        if (! Str::isUuid($id)) {
            return null;
        }

        $query = AffiliateAttribution::query()->whereKey($id);

        if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            $query->where('owner_type', $ownerType)->where('owner_id', $ownerId);
        }

        $row = $query->first(['affiliate_id', 'first_seen_at']);

        return $row === null ? null : new AttributionEvidence(
            $row->affiliate_id,
            $row->first_seen_at === null ? null : CarbonImmutable::instance($row->first_seen_at),
        );
    }

    private function assertId(string $id): void
    {
        if (! Str::isUuid($id)) {
            throw (new ModelNotFoundException)->setModel(AffiliateAttribution::class, [$id]);
        }
    }

    private function assertConnection(int $connectionIdentity): void
    {
        if (spl_object_id((new AffiliateAttribution)->getConnection()) !== $connectionIdentity) {
            throw new LogicException('Attribution recording requires a shared database connection.');
        }
    }

    private function record(AffiliateAttribution $row): AttributionConversionRecord
    {
        return new AttributionConversionRecord(
            (string) $row->getKey(),
            $row->affiliate_id,
            $row->affiliate_code,
            $row->affiliate_link_id,
            $row->affiliate_program_id,
            $row->subject_type,
            $row->subject_key,
            $row->subject_id,
            $row->subject_instance,
            $row->subject_title_snapshot,
            $row->voucher_code,
            $row->commission_override,
            $row->upline_levels,
            $row->channel,
            $row->origin,
            $row->sharer_user_id,
            $row->owner_type,
            $row->owner_id === null ? null : (string) $row->owner_id,
            $row->last_referred_at === null ? null : CarbonImmutable::instance($row->last_referred_at),
            $row->expires_at === null ? null : CarbonImmutable::instance($row->expires_at),
        );
    }
}
