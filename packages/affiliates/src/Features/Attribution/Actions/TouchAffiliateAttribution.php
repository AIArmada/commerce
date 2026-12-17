<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Data\AffiliateAttributionData;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionActivity;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkReader;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Queries\ReadAttributions;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\TrackingProgramGuard;
use AIArmada\Affiliates\Support\IpHasher;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use LogicException;
use RuntimeException;

final readonly class TouchAffiliateAttribution implements AttributionActivity
{
    public function __construct(
        private ReadAttributions $affiliateLookup,
        private TrackingProgramGuard $programs,
    ) {}

    public function touch(string $cookieValue, array $context = []): ?AffiliateAttributionData
    {
        $attribution = $this->affiliateLookup->findActiveAttributionByCookie($cookieValue);

        if (! $attribution) {
            return null;
        }

        return $attribution->getConnection()->transaction(function () use ($attribution, $context): ?AffiliateAttributionData {
            $affiliate = app(AffiliateProfileReader::class)->lock($attribution->affiliate_id, spl_object_id($attribution->getConnection()));

            if ($affiliate === null || ! $affiliate->canBeAttributed) {
                return null;
            }

            $locked = AffiliateAttribution::query()
                ->forOwner()
                ->where('cookie_value', $attribution->cookie_value)
                ->active()
                ->lockForUpdate()
                ->whereKey($attribution->getKey())
                ->first();

            if ($locked === null || $locked->affiliate_id !== $affiliate->reference->id
                || $locked->owner_type !== $affiliate->reference->ownerType
                || $locked->owner_id !== $affiliate->reference->ownerId) {
                return null;
            }

            $expiresAt = $this->resolveTouchExpiry($locked, $affiliate->reference->id, spl_object_id($locked->getConnection()));

            if ($expiresAt === false) {
                return null;
            }

            $this->fillAttribution($locked, $this->buildTouchPayload($locked, $context, $expiresAt));

            $now = CarbonImmutable::now();
            $locked->last_seen_at = $now;
            $locked->last_cookie_seen_at = $now;

            if ($locked->isDirty()) {
                $locked->save();
            }

            return $locked->toData();
        }, attempts: 3);
    }

    public function touchPassiveLanding(string $attributionId): void
    {
        $connection = (new AffiliateAttribution)->getConnection();
        if ($connection->transactionLevel() === 0) {
            throw new LogicException('Passive landing attribution requires the caller transaction.');
        }

        $preview = AffiliateAttribution::ownerScopeConfig()->enabled
            ? OwnerWriteGuard::findOrFailForOwner(AffiliateAttribution::class, $attributionId)
            : AffiliateAttribution::query()->whereKey($attributionId)->firstOrFail();

        $affiliate = app(AffiliateProfileReader::class)->lock($preview->affiliate_id, spl_object_id($connection));

        if ($affiliate === null || ! $affiliate->canBeAttributed) {
            throw new RuntimeException('Only active landing attributions can be touched passively.');
        }

        $attribution = AffiliateAttribution::ownerScopeConfig()->enabled
            ? OwnerWriteGuard::findOrFailForOwner(AffiliateAttribution::class, $attributionId, lockForUpdate: true)
            : AffiliateAttribution::query()->whereKey($attributionId)->lockForUpdate()->firstOrFail();

        if ($attribution->affiliate_id !== $preview->affiliate_id
            || $attribution->affiliate_program_id !== $preview->affiliate_program_id
            || $attribution->affiliate_link_id !== $preview->affiliate_link_id) {
            throw new RuntimeException('Only active landing attributions can be touched passively.');
        }

        if ($attribution->attribution_type !== 'landing'
            || ($attribution->expires_at !== null && $attribution->expires_at->lessThanOrEqualTo(CarbonImmutable::now()))) {
            throw new RuntimeException('Only active landing attributions can be touched passively.');
        }

        if ($attribution->affiliate_program_id !== null && $attribution->affiliate_program_id !== '') {
            $linkForEligibility = $this->matchingLinkId($attribution->affiliate_link_id, (string) $attribution->affiliate_program_id, $attribution->affiliate_id, spl_object_id($connection));

            if ($linkForEligibility === false) {
                throw new RuntimeException('Only active landing attributions can be touched passively.');
            }

            try {
                $cookieDays = $this->programs->lockEligibleForTracking(
                    $attribution->affiliate_id,
                    (string) $attribution->affiliate_program_id,
                    spl_object_id($connection),
                    CarbonImmutable::now(),
                    $linkForEligibility,
                );
            } catch (AuthorizationException) {
                throw new RuntimeException('Only active landing attributions can be touched passively.');
            }

            if ($cookieDays !== null) {
                $base = $attribution->last_referred_at ?? $attribution->first_seen_at ?? CarbonImmutable::now();
                $bound = CarbonImmutable::instance($base)->addDays($cookieDays);
                $existing = $attribution->expires_at !== null ? CarbonImmutable::instance($attribution->expires_at) : null;
                $candidate = $existing !== null && $existing->lessThan($bound) ? $existing : $bound;

                if (! $candidate->greaterThan(CarbonImmutable::now())) {
                    throw new RuntimeException('Only active landing attributions can be touched passively.');
                }

                $attribution->expires_at = $candidate;
            }
        }

        $now = CarbonImmutable::now();
        $attribution->last_seen_at = $now;
        $attribution->last_cookie_seen_at = $now;

        if (! $attribution->save()) {
            throw new RuntimeException('Attribution update was vetoed.');
        }
    }

    private function matchingLinkId(?string $linkId, ?string $programId, string $affiliateId, int $connectionIdentity): string | false | null
    {
        if ($linkId === null || $linkId === '' || $programId === null || $programId === '') {
            return null;
        }

        $reference = app(TrackingLinkReader::class)->lockProgramReference($linkId, $connectionIdentity);

        if ($reference === null || $reference->affiliateId !== $affiliateId || $reference->deactivatedAt !== null) {
            return false;
        }

        return $reference->programId === $programId ? $linkId : null;
    }

    private function resolveTouchExpiry(AffiliateAttribution $attribution, string $affiliateId, int $connectionIdentity): CarbonImmutable | false | null
    {
        $programId = $attribution->affiliate_program_id;

        if ($programId === null || $programId === '') {
            $ttl = (int) config('affiliates.tracking.attribution_ttl_days', 30);

            return $ttl > 0 ? CarbonImmutable::now()->addDays($ttl) : null;
        }

        $linkForEligibility = $this->matchingLinkId($attribution->affiliate_link_id, (string) $programId, $affiliateId, $connectionIdentity);

        if ($linkForEligibility === false) {
            return false;
        }

        try {
            $cookieDays = $this->programs->lockEligibleForTracking(
                $affiliateId,
                (string) $programId,
                $connectionIdentity,
                CarbonImmutable::now(),
                $linkForEligibility,
            );
        } catch (AuthorizationException) {
            return false;
        }

        $existing = $attribution->expires_at !== null ? CarbonImmutable::instance($attribution->expires_at) : null;

        if ($cookieDays === null) {
            return $existing;
        }

        $base = $attribution->last_referred_at ?? $attribution->first_seen_at ?? CarbonImmutable::now();
        $bound = CarbonImmutable::instance($base)->addDays($cookieDays);
        $candidate = $existing !== null && $existing->lessThan($bound) ? $existing : $bound;

        return $candidate->greaterThan(CarbonImmutable::now()) ? $candidate : false;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function buildTouchPayload(AffiliateAttribution $attribution, array $context, ?CarbonImmutable $expiresAt): array
    {
        $payload = [
            'cart_identifier' => $context['cart_identifier'] ?? $attribution->cart_identifier,
            'cart_instance' => $context['cart_instance'] ?? $attribution->cart_instance,
            'cookie_value' => $attribution->cookie_value,
            'voucher_code' => $context['voucher_code'] ?? $attribution->voucher_code,
            'source' => $context['source'] ?? $context['utm_source'] ?? $attribution->source,
            'medium' => $context['medium'] ?? $context['utm_medium'] ?? $attribution->medium,
            'campaign' => $context['campaign'] ?? $context['utm_campaign'] ?? $attribution->campaign,
            'term' => $context['term'] ?? $context['utm_term'] ?? $attribution->term,
            'content' => $context['content'] ?? $context['utm_content'] ?? $attribution->content,
            'landing_url' => $context['landing_url'] ?? $attribution->landing_url,
            'referrer_url' => $context['referrer_url'] ?? $attribution->referrer_url,
            'user_agent' => $context['user_agent'] ?? $attribution->user_agent,
            'ip_address' => array_key_exists('ip_address', $context)
                ? IpHasher::hash($context['ip_address'])
                : $attribution->ip_address,
            'expires_at' => $expiresAt,
        ];

        return $payload;
    }

    /** @param array<string, mixed> $payload */
    private function fillAttribution(AffiliateAttribution $attribution, array $payload): void
    {
        $nullableKeys = ['expires_at'];

        foreach ($payload as $key => $value) {
            if ($value === null && ! in_array($key, $nullableKeys, true)) {
                unset($payload[$key]);
            }
        }

        if ($payload !== []) {
            $attribution->fill($payload);
        }
    }
}
