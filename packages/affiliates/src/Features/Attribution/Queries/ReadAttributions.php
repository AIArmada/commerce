<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Queries;

use AIArmada\Affiliates\Data\AffiliateAttributionData;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionLookup;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateMetadataSelectionReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

final readonly class ReadAttributions implements AttributionLookup
{
    /** @param  list<array<string, mixed>>  $selections */
    public function lockPersistedLanding(string $id, array $selections): ?AffiliateAttribution
    {
        return $this->selectedLanding($id, $selections, null, true);
    }

    /** @param  list<array<string, mixed>>  $selections */
    public function findBrowserLanding(string $id, string $visitorKey, array $selections, bool $lock = false): ?AffiliateAttribution
    {
        return $visitorKey === '' ? null : $this->selectedLanding($id, $selections, $visitorKey, $lock);
    }

    /** @param  list<array<string, mixed>>  $selections */
    public function findSelectedLanding(string $id, string $linkId, array $selections): ?AffiliateAttribution
    {
        $landing = $this->selectedLanding($id, $selections, null, false);

        return $landing !== null && $landing->affiliate_link_id === $linkId ? $landing : null;
    }

    public function findGlobalActiveCookie(string $cookieValue): ?AffiliateAttribution
    {
        if (! OwnerContext::isExplicitGlobal()) {
            throw new AuthorizationException('Cross-owner cookie discovery requires explicit global context.');
        }

        if ($cookieValue === '' || mb_strlen($cookieValue) > 120 || str_contains($cookieValue, "\0")) {
            return null;
        }

        return AffiliateAttribution::query()->withoutOwnerScope()->useWritePdo()
            ->where('cookie_value', $cookieValue)
            ->active()
            ->orderByDesc('last_cookie_seen_at')
            ->orderByDesc('id')
            ->first();
    }

    /** @param  list<array<string, mixed>>  $selections */
    private function selectedLanding(string $id, array $selections, ?string $visitorKey, bool $lock): ?AffiliateAttribution
    {
        $model = new AffiliateAttribution;
        $connection = $model->getConnection();
        $ids = app(AffiliateMetadataSelectionReader::class)->globalMatchingIdsQuery($selections, spl_object_id($connection), $model->getTable());

        if (! Str::isUuid($id)) {
            return null;
        }

        if ($lock && $connection->transactionLevel() === 0) {
            throw new LogicException('A landing lock requires an active transaction.');
        }

        $query = AffiliateAttribution::query()->withoutOwnerScope()->useWritePdo()
            ->whereKey($id)
            ->where('attribution_type', 'landing')
            ->whereIn('affiliate_id', $ids);

        if ($visitorKey !== null) {
            $query->where('visitor_key', $visitorKey);
        }

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    public function affiliateIdForCookie(string $cookieValue): ?string
    {
        $attribution = $this->findActiveAttributionByCookie($cookieValue);

        if ($attribution === null) {
            return null;
        }

        $affiliate = app(AffiliateProfileReader::class)->find($attribution->affiliate_id, spl_object_id($attribution->getConnection()));

        return $affiliate !== null && $affiliate->canBeAttributed
            && $affiliate->reference->ownerType === $attribution->owner_type
            && $affiliate->reference->ownerId === $attribution->owner_id
            ? $affiliate->reference->id : null;
    }

    /** @return class-string<Model> */
    public function attributionModelClass(): string
    {
        return AffiliateAttribution::class;
    }

    public function attributionExistsForAffiliateProgram(string $attributionId, string $affiliateId, string $programId, ?string $ownerType, ?string $ownerId): bool
    {
        return AffiliateAttribution::query()
            ->whereKey($attributionId)
            ->where('affiliate_id', $affiliateId)
            ->where('affiliate_program_id', $programId)
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->exists();
    }

    public function attached(string $identifier, string $instance): ?AffiliateAttributionData
    {
        $query = AffiliateAttribution::query()
            ->where('cart_identifier', $identifier)
            ->where('cart_instance', $instance)
            ->active()
            ->orderByRaw('last_seen_at DESC NULLS LAST')
            ->latest('id');

        $this->applyOwnerScope($query);

        return $query->first()?->toData();
    }

    public function findActiveAttributionByCookie(string $cookieValue): ?AffiliateAttribution
    {
        return $this->findAttributionByCookie($cookieValue);
    }

    private function findAttributionByCookie(?string $cookieValue): ?AffiliateAttribution
    {
        if (! is_string($cookieValue) || $cookieValue === '') {
            return null;
        }

        $candidates = [$cookieValue];

        try {
            $decrypted = decrypt($cookieValue);

            if (is_string($decrypted) && $decrypted !== '') {
                $candidates[] = $decrypted;
            }
        } catch (Throwable) {
        }

        $query = AffiliateAttribution::query()
            ->whereIn('cookie_value', array_values(array_unique($candidates)))
            ->active()
            ->orderByRaw('last_cookie_seen_at DESC NULLS LAST')
            ->latest('id');

        $this->applyOwnerScope($query);

        return $query->first();
    }

    private function applyOwnerScope(Builder $query): void
    {
        if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            return;
        }

        $owner = OwnerContext::resolve();
        OwnerContext::assertResolvedOrExplicitGlobal($owner);
        OwnerQuery::applyToEloquentBuilder($query, $owner, false);
    }
}
