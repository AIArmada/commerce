<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Data\AffiliateAttributionData;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionTracking;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkReader;
use AIArmada\Affiliates\Features\Attribution\Data\VisitTouchpointData;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Queries\ReadAttributions;
use AIArmada\Affiliates\Features\Fraud\Api\FraudApi;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateDirectory;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfile;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\TrackingProgramGuard;
use AIArmada\Affiliates\Support\IpHasher;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class TrackAffiliateVisit implements AttributionTracking
{
    public function __construct(
        private AffiliateDirectory $affiliateLookup,
        private ReadAttributions $attributions,
        private FraudApi $fraud,
        private TrackingProgramGuard $programs,
        private RecordAffiliateTouchpoint $touchpoints,
    ) {}

    public function track(string $code, array $context = [], ?string $cookieValue = null): ?AffiliateAttributionData
    {
        $identity = $this->affiliateLookup->findByCode($code);

        if ($identity === null || ! $identity->canBeAttributed) {
            return null;
        }

        $connection = (new AffiliateAttribution)->getConnection();
        $profiles = app(AffiliateProfileReader::class);
        $affiliate = $profiles->find($identity->id, spl_object_id($connection));

        if ($affiliate === null || ! $affiliate->canBeAttributed) {
            return null;
        }

        if ($this->isRateLimited($affiliate, $context)) {
            return null;
        }

        if ($this->isSelfReferral($affiliate)) {
            return null;
        }

        if ($this->isFingerprintBlocked($affiliate, $context)) {
            return null;
        }

        if (! $this->fraud->analyzeClick($affiliate->reference->id, is_string($context['ip_address'] ?? null) ? $context['ip_address'] : null, is_string($context['user_agent'] ?? null) ? $context['user_agent'] : null)->allowed) {
            return null;
        }

        return $connection->transaction(function () use ($affiliate, $context, $cookieValue, $profiles, $connection): ?AffiliateAttributionData {
            $locked = $profiles->lock($affiliate->reference->id, spl_object_id($connection));

            if ($locked === null || ! $locked->canBeAttributed || $this->isSelfReferral($locked) || $this->isFingerprintBlocked($locked, $context)) {
                return null;
            }

            return $this->storeCookieAttribution($locked, $context, $cookieValue)?->toData();
        }, attempts: 3);
    }

    /** @param array<string, mixed> $context */
    private function storeCookieAttribution(AffiliateProfile $affiliate, array $context, ?string $cookieValue): ?AffiliateAttribution
    {
        $resolved = $this->resolveLinkProgram($affiliate, $context);

        if ($resolved === null) {
            return null;
        }

        $payload = $this->buildAttributionPayload($affiliate, $context);
        $payload['affiliate_program_id'] = $resolved['programId'];
        $payload['affiliate_link_id'] = $resolved['linkId'];

        if ($resolved['programId'] !== null) {
            $payload['expires_at'] = $resolved['cookieDays'] !== null
                ? CarbonImmutable::now()->addDays($resolved['cookieDays'])
                : null;
        }

        if (! $cookieValue) {
            $cookieValue = (string) Str::uuid();
        }

        $payload['cookie_value'] = $cookieValue;

        $candidate = $this->attributions->findActiveAttributionByCookie($cookieValue);
        $attribution = $candidate === null ? null : AffiliateAttribution::query()
            ->forOwner()
            ->where('cookie_value', $candidate->cookie_value)
            ->active()
            ->lockForUpdate()
            ->whereKey($candidate->getKey())
            ->first();

        if ($candidate !== null && ($attribution === null
            || $attribution->owner_type !== $affiliate->reference->ownerType
            || (string) $attribution->owner_id !== (string) $affiliate->reference->ownerId
            || ! $this->fingerprintMatches($attribution, $payload['fingerprint'] ?? null))) {
            $cookieValue = (string) Str::uuid();
            $payload['cookie_value'] = $cookieValue;
            $attribution = null;
        } elseif ($attribution !== null) {
            $payload['cookie_value'] = $attribution->cookie_value;
        } elseif (AffiliateAttribution::query()->forOwner()->where('cookie_value', $cookieValue)->exists()) {
            $payload['cookie_value'] = (string) Str::uuid();
        }

        $referredAt = CarbonImmutable::now();

        if ($attribution) {
            $explicitNullable = ['affiliate_program_id', 'affiliate_link_id'];

            if ($resolved['linkId'] !== null || $attribution->affiliate_id !== $affiliate->reference->id) {
                $explicitNullable = [...$explicitNullable, 'subject_type', 'subject_key', 'subject_id', 'subject_instance', 'subject_title_snapshot'];
            }

            $this->fillAttribution($attribution, $payload, $explicitNullable);
        } else {
            if (! isset($payload['cart_instance'])) {
                $payload['cart_instance'] = 'default';
            }

            $attribution = new AffiliateAttribution(Arr::except($payload, ['owner_type', 'owner_id']));
            $attribution->forceFill(Arr::only($payload, ['owner_type', 'owner_id']));
            $attribution->first_seen_at = $referredAt;
        }

        $attribution->last_referred_at = $referredAt;
        $attribution->last_cookie_seen_at = $referredAt;
        $attribution->last_seen_at = $referredAt;
        $attribution->expires_at = $payload['expires_at'];
        if (! $attribution->save()) {
            throw new RuntimeException('Unable to persist affiliate attribution.');
        }

        $this->touchpoints->recordVisit(new VisitTouchpointData(
            attributionId: $attribution->id,
            affiliateId: $affiliate->reference->id,
            affiliateCode: $affiliate->code,
            source: $payload['source'],
            medium: $payload['medium'],
            campaign: $payload['campaign'],
            term: $payload['term'],
            content: $payload['content'],
            ipAddressHash: $payload['ip_address'],
            visitKind: 'referral',
            linkId: $resolved['linkId'],
            visitorKey: $payload['visitor_key'],
            channel: $payload['channel'],
            origin: $payload['origin'],
            url: $payload['landing_url'],
            subjectType: $attribution->subject_type,
            subjectKey: $attribution->subject_key,
            subjectId: $attribution->subject_id,
            touchedAt: $referredAt,
            userAgent: $payload['user_agent'],
            fingerprint: $payload['fingerprint'],
        ));

        return $attribution;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{programId: ?string, cookieDays: ?int, linkId: ?string}|null
     */
    private function resolveLinkProgram(AffiliateProfile $affiliate, array $context): ?array
    {
        $linkId = $context['affiliate_link_id'] ?? null;

        if (! is_string($linkId) || $linkId === '') {
            return ['programId' => null, 'cookieDays' => null, 'linkId' => null];
        }

        if (! Str::isUuid($linkId)) {
            return null;
        }

        $link = AffiliateLink::query()->withoutGlobalScope('affiliate_owner')
            ->whereKey($linkId)->first();

        if ($link === null || $link->affiliate_id !== $affiliate->reference->id
            || $link->deactivated_at !== null || $link->external_referral_parameter !== null) {
            return null;
        }

        if ($link->program_id === null || $link->program_id === '') {
            $reference = app(TrackingLinkReader::class)->lockProgramReference(
                (string) $link->getKey(),
                spl_object_id((new AffiliateAttribution)->getConnection()),
            );

            if ($reference === null || $reference->affiliateId !== $affiliate->reference->id || $reference->deactivatedAt !== null
                || $reference->programId !== null || $reference->externalReferralParameter !== null) {
                return null;
            }

            return ['programId' => null, 'cookieDays' => null, 'linkId' => (string) $link->getKey()];
        }

        try {
            $cookieDays = $this->programs->lockEligibleForTracking(
                $affiliate->reference->id,
                (string) $link->program_id,
                spl_object_id((new AffiliateAttribution)->getConnection()),
                CarbonImmutable::now(),
                (string) $link->getKey(),
            );
        } catch (AuthorizationException) {
            return null;
        }

        return ['programId' => (string) $link->program_id, 'cookieDays' => $cookieDays, 'linkId' => (string) $link->getKey()];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function buildAttributionPayload(AffiliateProfile $affiliate, array $context): array
    {
        $expiresAt = null;
        $ttl = (int) config('affiliates.tracking.attribution_ttl_days', 30);

        if ($ttl > 0) {
            $expiresAt = CarbonImmutable::now()->addDays($ttl);
        }

        $subjectType = $context['subject_type'] ?? null;
        $subjectTitleSnapshot = $this->normalizeSubjectTitleSnapshot(
            $context['subject_title_snapshot'] ?? null
        );

        return [
            'affiliate_id' => $affiliate->reference->id,
            'affiliate_code' => $affiliate->code,
            'subject_type' => $subjectType,
            'subject_key' => $context['subject_key'] ?? null,
            'subject_id' => $context['subject_id'] ?? null,
            'subject_instance' => $context['subject_instance'] ?? 'default',
            'subject_title_snapshot' => $subjectTitleSnapshot,
            'cart_identifier' => $context['cart_identifier'] ?? null,
            'cart_instance' => $context['cart_instance'] ?? 'default',
            'cookie_value' => $context['cookie_value'] ?? null,
            'voucher_code' => $context['voucher_code'] ?? null,
            'source' => $context['source'] ?? $context['utm_source'] ?? null,
            'medium' => $context['medium'] ?? $context['utm_medium'] ?? null,
            'campaign' => $context['campaign'] ?? $context['utm_campaign'] ?? null,
            'term' => $context['term'] ?? $context['utm_term'] ?? null,
            'content' => $context['content'] ?? $context['utm_content'] ?? null,
            'landing_url' => $context['landing_url'] ?? null,
            'referrer_url' => $context['referrer_url'] ?? null,
            'user_agent' => $context['user_agent'] ?? null,
            'ip_address' => IpHasher::hash($context['ip_address'] ?? null),
            'user_id' => $context['user_id'] ?? $this->resolveUserId(),
            'visitor_key' => $context['visitor_key'] ?? null,
            'channel' => $context['channel'] ?? null,
            'origin' => $context['origin'] ?? null,
            'affiliate_link_id' => $context['affiliate_link_id'] ?? null,
            'attribution_type' => $context['attribution_type'] ?? null,
            'sharer_user_id' => $context['sharer_user_id'] ?? null,
            'fingerprint' => $this->resolveFingerprint($context),
            'metadata' => $this->mergeMetadata($context),
            'owner_type' => $affiliate->reference->ownerType,
            'owner_id' => $affiliate->reference->ownerId,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $explicitNullableKeys
     */
    private function fillAttribution(AffiliateAttribution $attribution, array $payload, array $explicitNullableKeys = []): void
    {
        $nullableKeys = ['expires_at', ...$explicitNullableKeys];

        foreach ($payload as $key => $value) {
            if ($value === null && ! in_array($key, $nullableKeys, true)) {
                unset($payload[$key]);
            }
        }

        if ($payload !== []) {
            $attribution->fill($payload);
        }
    }

    private function applyOwnerScope(Builder $query): Builder
    {
        if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            return $query;
        }

        $owner = $this->resolveOwner();
        OwnerContext::assertResolvedOrExplicitGlobal($owner);

        return OwnerQuery::applyToEloquentBuilder($query, $owner, false);
    }

    private function resolveOwner(): ?Model
    {
        if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            return null;
        }

        return OwnerContext::resolve();
    }

    private function resolveUserId(): ?string
    {
        if (! app()->bound('request')) {
            return null;
        }

        $user = request()->user();

        if ($user !== null) {
            $id = $user->getAuthIdentifier();

            return $id !== null ? (string) $id : null;
        }

        return null;
    }

    /** @param array<string, mixed> $context */
    private function isRateLimited(AffiliateProfile $affiliate, array $context): bool
    {
        $config = config('affiliates.tracking.ip_rate_limit', []);

        if (! ($config['enabled'] ?? false)) {
            return false;
        }

        $ip = $context['ip_address'] ?? (app()->bound('request') ? request()->ip() : null);

        if (! is_string($ip) || $ip === '') {
            return false;
        }

        $max = (int) ($config['max'] ?? 0);
        $decay = (int) ($config['decay_minutes'] ?? 1);

        if ($max <= 0) {
            return false;
        }

        $key = sprintf('affiliates:ip-rate:%s:%s', $affiliate->reference->id, IpHasher::hash($ip));

        if (Cache::store()->add($key, 1, CarbonImmutable::now()->addMinutes($decay))) {
            return false;
        }

        return (int) Cache::store()->increment($key) > $max;
    }

    private function fingerprintMatches(AffiliateAttribution $attribution, ?string $fingerprint): bool
    {
        if ($fingerprint === null || $attribution->fingerprint === null) {
            return true;
        }

        return hash_equals($attribution->fingerprint, $fingerprint);
    }

    private function isSelfReferral(AffiliateProfile $affiliate): bool
    {
        if (! config('affiliates.tracking.block_self_referral', false)) {
            return false;
        }

        $owner = $this->resolveOwner();

        if (! $owner || ! $affiliate->reference->ownerId || ! $affiliate->reference->ownerType) {
            return false;
        }

        return $owner->getMorphClass() === $affiliate->reference->ownerType
            && (string) $owner->getKey() === (string) $affiliate->reference->ownerId;
    }

    /** @param array<string, mixed> $context */
    private function isFingerprintBlocked(AffiliateProfile $affiliate, array $context): bool
    {
        $fingerprintConfig = config('affiliates.tracking.fingerprint', []);

        if (! ($fingerprintConfig['enabled'] ?? false)) {
            return false;
        }

        $fingerprint = $this->resolveFingerprint($context);

        if (! $fingerprint) {
            return false;
        }

        if (! ($fingerprintConfig['block_duplicates'] ?? false)) {
            return false;
        }

        $query = AffiliateAttribution::query()
            ->where('affiliate_id', $affiliate->reference->id)
            ->where('fingerprint', $fingerprint)
            ->active();

        $this->applyOwnerScope($query);

        return $query->exists();
    }

    /** @param array<string, mixed> $context */
    private function resolveFingerprint(array $context): ?string
    {
        $fingerprintConfig = config('affiliates.tracking.fingerprint', []);

        if (! ($fingerprintConfig['enabled'] ?? false)) {
            return null;
        }

        $ua = $context['user_agent'] ?? (app()->bound('request') ? request()->userAgent() : null);
        $ip = $context['ip_address'] ?? (app()->bound('request') ? request()->ip() : null);

        if (! $ua && ! $ip) {
            return null;
        }

        return IpHasher::fingerprint($ip, $ua);
    }

    private function normalizeSubjectTitleSnapshot(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return Str::limit($value, 200, '');
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function mergeMetadata(array $context): array
    {
        $metadata = $context['metadata'] ?? [];

        if (! is_array($metadata)) {
            return [];
        }

        return array_diff_key($metadata, array_flip([
            'affiliate_id', 'affiliate_code', 'affiliate_attribution_id', 'affiliate_link_id', 'affiliate_program_id', 'program_id',
            'subject_type', 'subject_key', 'subject_id', 'subject_instance',
            'subject_title_snapshot', 'voucher_code', 'source', 'medium', 'campaign',
            'term', 'content', 'landing_url', 'referrer_url', 'user_agent', 'ip_address',
            'user_id', 'visitor_key', 'channel', 'origin', 'sharer_user_id', 'fingerprint',
        ]));
    }
}
