<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Data\AffiliateAttributionData;
use AIArmada\Affiliates\Events\AffiliateAttributed;
use AIArmada\Affiliates\Exceptions\AffiliateNotFoundException;
use AIArmada\Affiliates\Features\Attribution\Api\CartAttribution;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkReader;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Attribution\Queries\ReadAttributions;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfile;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\TrackingProgramGuard;
use AIArmada\Affiliates\Features\Webhooks\Api\WebhookApi;
use AIArmada\Affiliates\Support\IpHasher;
use AIArmada\Cart\Cart;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

final readonly class AttachAffiliateToCart implements CartAttribution
{
    public function __construct(
        private Dispatcher $events,
        private WebhookApi $webhooks,
        private ReadAttributions $affiliateLookup,
        private DeleteAttributions $removal,
        private TrackingProgramGuard $programs,
    ) {}

    public function attach(string $affiliateId, Cart $cart, array $context = []): ?AffiliateAttributionData
    {
        $connection = (new AffiliateAttribution)->getConnection();
        app(AffiliateAccessGuard::class)->assertConnection(spl_object_id($connection));

        if ($connection !== (new AffiliateTouchpoint)->getConnection()) {
            throw new LogicException('Cart attribution requires a shared database connection.');
        }

        return $connection->transaction(function () use ($affiliateId, $cart, $context, $connection): ?AffiliateAttributionData {
            $affiliate = app(AffiliateProfileReader::class)->lock($affiliateId, spl_object_id($connection))
                ?? throw new ModelNotFoundException('Affiliate not found.');

            return $this->attachLocked($affiliate, $cart, $context);
        }, attempts: 3);
    }

    public function attachFromCookie(Cart $cart, string $cookieValue, array $context = []): ?AffiliateAttributionData
    {
        $attribution = $this->affiliateLookup->findActiveAttributionByCookie($cookieValue);

        if ($attribution === null) {
            return null;
        }

        $affiliate = app(AffiliateProfileReader::class)->find($attribution->affiliate_id, spl_object_id($attribution->getConnection()));

        if ($affiliate === null || ! $affiliate->canBeAttributed
            || $affiliate->reference->ownerType !== $attribution->owner_type
            || $affiliate->reference->ownerId !== $attribution->owner_id) {
            return null;
        }

        $context = array_merge([
            'cookie_value' => $cookieValue,
            'source' => $context['source'] ?? $attribution->source,
            'medium' => $context['medium'] ?? $attribution->medium,
            'campaign' => $context['campaign'] ?? $attribution->campaign,
            'term' => $context['term'] ?? $attribution->term,
            'content' => $context['content'] ?? $attribution->content,
            'landing_url' => $context['landing_url'] ?? $attribution->landing_url,
            'referrer_url' => $context['referrer_url'] ?? $attribution->referrer_url,
        ], $context);

        return $this->attach($affiliate->reference->id, $cart, $context);
    }

    public function detach(Cart $cart): void
    {
        AffiliateAttribution::query()->forOwner()
            ->where('cart_identifier', $cart->getIdentifier())
            ->where('cart_instance', $cart->instance())
            ->active()
            ->update(['expires_at' => CarbonImmutable::now()]);
    }

    /** @param array<string, mixed> $context */
    private function attachLocked(AffiliateProfile $affiliate, Cart $cart, array $context): ?AffiliateAttributionData
    {
        if (! $affiliate->canBeAttributed) {
            throw new AffiliateNotFoundException("Affiliate {$affiliate->code} cannot receive attribution.");
        }

        if ($this->isSelfReferral($affiliate)) {
            return null;
        }

        $identifier = $cart->getIdentifier();
        $instance = $cart->instance();

        $attributionQuery = AffiliateAttribution::query()
            ->where('affiliate_id', $affiliate->reference->id)
            ->where('cart_identifier', $identifier)
            ->where('cart_instance', $instance);

        $this->applyOwnerScope($attributionQuery);

        $attribution = $attributionQuery->lockForUpdate()->first();

        $payload = $this->buildAttributionPayload($affiliate, $cart, $context);
        $referredAt = CarbonImmutable::now();

        if (! $attribution && isset($payload['cookie_value'])) {
            $attribution = $this->findAttributionByCookie((string) $payload['cookie_value']);
        }

        if ($attribution && ($attribution->owner_type !== $affiliate->reference->ownerType || (string) $attribution->owner_id !== (string) $affiliate->reference->ownerId)) {
            $attribution = null;
        }

        $resolved = $this->resolveCartProgram($affiliate, $context, $attribution);

        if ($resolved === null) {
            return null;
        }

        $payload['affiliate_program_id'] = $resolved['programId'];

        if ($resolved['explicitIdentity'] || $resolved['linkId'] !== null) {
            $payload['affiliate_link_id'] = $resolved['linkId'];
        }

        $expiresAt = $this->resolveCartExpiresAt($resolved, $attribution, $payload['expires_at'] ?? null);

        if ($expiresAt === false) {
            return null;
        }

        $payload['expires_at'] = $expiresAt;
        $existingAttribution = $attribution;

        if ($attribution) {
            $explicitNullable = [];

            if ($resolved['explicitIdentity']) {
                $explicitNullable = ['affiliate_program_id', 'affiliate_link_id'];

                if ($resolved['identityReplaced']) {
                    $explicitNullable = [...$explicitNullable, 'subject_type', 'subject_id', 'subject_title_snapshot'];
                }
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

        $passiveProgramReuse = $resolved['programId'] !== null && ! $resolved['explicitEvent'] && $existingAttribution !== null;

        if (! $passiveProgramReuse) {
            $attribution->last_referred_at = $referredAt;
        }

        $attribution->last_seen_at = $referredAt;
        if (isset($payload['cookie_value'])) {
            $attribution->last_cookie_seen_at = $referredAt;
        }
        $attribution->expires_at = $payload['expires_at'];
        $attribution->save();
        $this->recordTouchpoint($attribution, $affiliate, $payload);
        $this->pruneAttributionOverflow($identifier, $instance, $affiliate->reference->ownerType, $affiliate->reference->ownerId);

        if ($this->shouldDispatch('dispatch_attributed')) {
            $this->events->dispatch(
                new AffiliateAttributed(
                    $affiliate->data,
                    $attribution->toData()
                )
            );
        }

        $attributionData = $attribution->toData();

        if ($this->shouldDispatch('dispatch_webhooks')) {
            $this->webhooks->dispatch('attribution', $attributionData->toArray());
        }

        return $attributionData;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{programId: ?string, linkId: ?string, cookieDays: ?int, freshLink: bool, explicitIdentity: bool, explicitEvent: bool, identityReplaced: bool}|null
     */
    private function resolveCartProgram(AffiliateProfile $affiliate, array $context, ?AffiliateAttribution $attribution): ?array
    {
        $connectionIdentity = spl_object_id((new AffiliateAttribution)->getConnection());
        $identityReplaced = $attribution !== null && $attribution->affiliate_id !== $affiliate->reference->id;
        $linkId = $context['affiliate_link_id'] ?? null;

        if (is_string($linkId) && $linkId !== '') {
            if (! Str::isUuid($linkId)) {
                return null;
            }

            $link = AffiliateLink::query()->withoutGlobalScope('affiliate_owner')
                ->whereKey($linkId)->first();

            if ($link === null || $link->affiliate_id !== $affiliate->reference->id || $link->deactivated_at !== null) {
                return null;
            }

            if ($link->program_id === null || $link->program_id === '') {
                $reference = app(TrackingLinkReader::class)->lockProgramReference((string) $link->getKey(), $connectionIdentity);

                if ($reference === null || $reference->affiliateId !== $affiliate->reference->id || $reference->deactivatedAt !== null
                    || $reference->programId !== null || $reference->externalReferralParameter !== null) {
                    return null;
                }

                return ['programId' => null, 'linkId' => (string) $link->getKey(), 'cookieDays' => null, 'freshLink' => true, 'explicitIdentity' => true, 'explicitEvent' => true, 'identityReplaced' => $identityReplaced];
            }

            $cookieDays = $this->eligibleCookieDays($affiliate->reference->id, (string) $link->program_id, $connectionIdentity, (string) $link->getKey());

            if ($cookieDays === false) {
                return null;
            }

            return ['programId' => (string) $link->program_id, 'linkId' => (string) $link->getKey(), 'cookieDays' => $cookieDays, 'freshLink' => true, 'explicitIdentity' => true, 'explicitEvent' => true, 'identityReplaced' => $identityReplaced];
        }

        if ($attribution !== null && $attribution->affiliate_id === $affiliate->reference->id
            && $attribution->affiliate_program_id !== null && $attribution->affiliate_program_id !== '') {
            $linkForEligibility = null;

            if ($attribution->affiliate_link_id !== null && $attribution->affiliate_link_id !== '') {
                $reference = app(TrackingLinkReader::class)->lockProgramReference($attribution->affiliate_link_id, $connectionIdentity);

                if ($reference === null || $reference->affiliateId !== $affiliate->reference->id || $reference->deactivatedAt !== null) {
                    return null;
                }

                if ($reference->programId === (string) $attribution->affiliate_program_id) {
                    $linkForEligibility = $attribution->affiliate_link_id;
                }
            }

            $cookieDays = $this->eligibleCookieDays($affiliate->reference->id, (string) $attribution->affiliate_program_id, $connectionIdentity, $linkForEligibility);

            if ($cookieDays === false) {
                return null;
            }

            return ['programId' => (string) $attribution->affiliate_program_id, 'linkId' => $attribution->affiliate_link_id, 'cookieDays' => $cookieDays, 'freshLink' => false, 'explicitIdentity' => false, 'explicitEvent' => false, 'identityReplaced' => false];
        }

        $programId = $context['affiliate_program_id'] ?? null;

        if (is_string($programId) && $programId !== '') {
            if (! Str::isUuid($programId)) {
                return null;
            }

            $keepLink = $attribution !== null && $attribution->affiliate_id === $affiliate->reference->id
                && $attribution->affiliate_program_id === $programId;
            $linkId = $keepLink ? $attribution->affiliate_link_id : null;

            $cookieDays = $this->eligibleCookieDays($affiliate->reference->id, $programId, $connectionIdentity, null);

            if ($cookieDays === false) {
                return null;
            }

            return ['programId' => $programId, 'linkId' => $linkId, 'cookieDays' => $cookieDays, 'freshLink' => false, 'explicitIdentity' => true, 'explicitEvent' => true, 'identityReplaced' => $identityReplaced];
        }

        return ['programId' => null, 'linkId' => $identityReplaced ? null : $attribution?->affiliate_link_id, 'cookieDays' => null, 'freshLink' => false, 'explicitIdentity' => $identityReplaced, 'explicitEvent' => $identityReplaced, 'identityReplaced' => $identityReplaced];
    }

    private function eligibleCookieDays(string $affiliateId, string $programId, int $connectionIdentity, ?string $linkId): false | int | null
    {
        try {
            return $this->programs->lockEligibleForTracking($affiliateId, $programId, $connectionIdentity, CarbonImmutable::now(), $linkId);
        } catch (AuthorizationException) {
            return false;
        }
    }

    /**
     * @param  array{programId: ?string, linkId: ?string, cookieDays: ?int, freshLink: bool, explicitEvent: bool}  $resolved
     */
    private function resolveCartExpiresAt(array $resolved, ?AffiliateAttribution $attribution, mixed $expiresAt): CarbonImmutable | false | null
    {
        if ($resolved['programId'] === null) {
            return $expiresAt instanceof CarbonImmutable ? $expiresAt : null;
        }

        if ($resolved['explicitEvent']) {
            return $resolved['cookieDays'] !== null ? CarbonImmutable::now()->addDays($resolved['cookieDays']) : null;
        }

        $now = CarbonImmutable::now();
        $existing = $attribution !== null && $attribution->expires_at !== null
            ? CarbonImmutable::instance($attribution->expires_at)
            : null;

        if ($existing !== null && ! $existing->greaterThan($now)) {
            return false;
        }

        if ($resolved['cookieDays'] === null) {
            return $existing;
        }

        $base = $attribution->last_referred_at ?? $attribution->first_seen_at ?? $now;
        $bound = CarbonImmutable::instance($base)->addDays($resolved['cookieDays']);
        $candidate = $existing !== null && $existing->lessThan($bound) ? $existing : $bound;

        return $candidate->greaterThan($now) ? $candidate : false;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function buildAttributionPayload(AffiliateProfile $affiliate, ?Cart $cart, array $context): array
    {
        $expiresAt = null;
        $ttl = (int) config('affiliates.tracking.attribution_ttl_days', 30);

        if ($ttl > 0) {
            $expiresAt = CarbonImmutable::now()->addDays($ttl);
        }

        $cartIdentifier = $cart?->getIdentifier() ?? ($context['cart_identifier'] ?? null);
        $cartInstance = $cart?->instance() ?? ($context['cart_instance'] ?? null);
        $subjectType = $context['subject_type'] ?? null;
        $subjectKey = $context['subject_key'] ?? $cartIdentifier;
        $subjectId = $context['subject_id'] ?? null;
        $subjectInstance = $context['subject_instance'] ?? $cartInstance;
        $subjectTitleSnapshot = $this->normalizeSubjectTitleSnapshot(
            $context['subject_title_snapshot'] ?? null
        );

        if (! $cartInstance && $cart) {
            $cartInstance = 'default';
        }

        if (! $subjectInstance && $cart) {
            $subjectInstance = 'default';
        }

        return [
            'affiliate_id' => $affiliate->reference->id,
            'affiliate_code' => $affiliate->code,
            'subject_type' => $subjectType,
            'subject_key' => $subjectKey,
            'subject_id' => $subjectId,
            'subject_instance' => $subjectInstance,
            'subject_title_snapshot' => $subjectTitleSnapshot,
            'cart_identifier' => $cartIdentifier,
            'cart_instance' => $cartInstance,
            'affiliate_link_id' => $context['affiliate_link_id'] ?? null,
            'affiliate_program_id' => $context['affiliate_program_id'] ?? null,
            'attribution_type' => $context['attribution_type'] ?? null,
            'visitor_key' => $context['visitor_key'] ?? null,
            'channel' => $context['channel'] ?? null,
            'origin' => $context['origin'] ?? null,
            'sharer_user_id' => $context['sharer_user_id'] ?? null,
            'fingerprint' => config('affiliates.tracking.fingerprint.enabled', false) && (isset($context['ip_address']) || isset($context['user_agent']))
                ? IpHasher::fingerprint($context['ip_address'] ?? null, $context['user_agent'] ?? null)
                : ($context['fingerprint'] ?? null),
            'cookie_value' => $context['cookie_value'] ?? null,
            'voucher_code' => $context['voucher_code'] ?? null,
            'commission_override' => $context['commission_override'] ?? null,
            'upline_levels' => $context['upline_levels'] ?? null,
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
            'metadata' => $this->mergeMetadata($context),
            'owner_type' => $affiliate->reference->ownerType,
            'owner_id' => $affiliate->reference->ownerId,
            'expires_at' => $expiresAt,
        ];
    }

    /** @param array<string, mixed> $payload */
    private function recordTouchpoint(
        AffiliateAttribution $attribution,
        AffiliateProfile $affiliate,
        array $payload
    ): void {
        $touchpoint = new AffiliateTouchpoint([
            'affiliate_attribution_id' => $attribution->getKey(),
            'touchpoint_type' => 'cart',
            'ip_address' => $payload['ip_address'],
            'user_agent' => $payload['user_agent'],
            'fingerprint' => config('affiliates.tracking.fingerprint.enabled', false) ? $payload['fingerprint'] : null,
            'affiliate_id' => $affiliate->reference->id,
            'affiliate_code' => $affiliate->code,
            'subject_type' => $payload['subject_type'] ?? $attribution->subject_type,
            'subject_key' => $payload['subject_key'] ?? $attribution->subject_key,
            'subject_id' => $payload['subject_id'] ?? $attribution->subject_id,
            'subject_instance' => $payload['subject_instance'] ?? $attribution->subject_instance,
            'subject_title_snapshot' => $payload['subject_title_snapshot'] ?? $attribution->subject_title_snapshot,
            'affiliate_link_id' => $payload['affiliate_link_id'] ?? $attribution->affiliate_link_id,
            'visitor_key' => $payload['visitor_key'] ?? $attribution->visitor_key,
            'channel' => $payload['channel'] ?? $attribution->channel,
            'origin' => $payload['origin'] ?? $attribution->origin,
            'source' => $payload['source'] ?? null,
            'medium' => $payload['medium'] ?? null,
            'campaign' => $payload['campaign'] ?? null,
            'term' => $payload['term'] ?? null,
            'content' => $payload['content'] ?? null,
            'metadata' => [
                'utm' => [
                    'source' => $payload['source'] ?? null,
                    'medium' => $payload['medium'] ?? null,
                    'campaign' => $payload['campaign'] ?? null,
                    'term' => $payload['term'] ?? null,
                    'content' => $payload['content'] ?? null,
                ],
            ],
            'touched_at' => CarbonImmutable::now(),
        ]);
        $touchpoint->forceFill([
            'owner_type' => $attribution->owner_type ?? $affiliate->reference->ownerType,
            'owner_id' => $attribution->owner_id ?? $affiliate->reference->ownerId,
        ]);
        if (! $touchpoint->save()) {
            throw new RuntimeException('Cart touchpoint persistence was vetoed.');
        }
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

    private function findAttributionByCookie(?string $cookieValue): ?AffiliateAttribution
    {
        $cookieCandidates = $this->resolveCookieCandidates($cookieValue);

        if ($cookieCandidates === []) {
            return null;
        }

        $query = AffiliateAttribution::query()
            ->whereIn('cookie_value', $cookieCandidates)
            ->active()
            ->orderByRaw('last_cookie_seen_at DESC NULLS LAST')
            ->orderByDesc('id');

        $this->applyOwnerScope($query);

        return $query->lockForUpdate()->first();
    }

    /** @return list<string> */
    private function resolveCookieCandidates(?string $cookieValue): array
    {
        if (! is_string($cookieValue) || $cookieValue === '') {
            return [];
        }

        $candidates = [$cookieValue];

        try {
            $decryptedCookieValue = decrypt($cookieValue);

            if (is_string($decryptedCookieValue) && $decryptedCookieValue !== '') {
                $candidates[] = $decryptedCookieValue;
            }
        } catch (DecryptException) {
        }

        return array_values(array_unique($candidates));
    }

    private function pruneAttributionOverflow(
        ?string $cartIdentifier,
        ?string $cartInstance,
        ?string $ownerType,
        ?string $ownerId
    ): void {
        $max = (int) config('affiliates.tracking.max_attributions_per_identifier', 0);

        if ($max <= 0 || ! $cartIdentifier) {
            return;
        }

        $query = AffiliateAttribution::query()
            ->where('cart_identifier', $cartIdentifier)
            ->when($cartInstance, static fn (Builder $builder, string $instance): Builder => $builder->where(
                'cart_instance',
                $instance
            ));

        if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            if ($ownerType && $ownerId) {
                $query->where('owner_type', $ownerType)->where('owner_id', $ownerId);
            } else {
                $query->whereNull('owner_type')->whereNull('owner_id');
            }
        }

        $excess = (clone $query)->count() - $max;

        if ($excess <= 0) {
            return;
        }

        $toDelete = (clone $query)
            ->reorder()
            ->orderByRaw('last_seen_at ASC NULLS FIRST')
            ->orderBy('id')
            ->limit($excess)
            ->pluck('id')
            ->all();

        $this->removal->deleteMany(array_values(array_map('strval', $toDelete)));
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

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function mergeMetadata(array $context): array
    {
        $metadata = $context['metadata'] ?? Arr::only($context, ['coupon', 'notes', 'utm']);

        return Arr::except($metadata, [
            'affiliate_id', 'affiliate_code', 'affiliate_attribution_id',
            'subject_type', 'subject_key', 'subject_id', 'subject_instance',
            'subject_title_snapshot', 'origin', 'voucher_code', 'program_id',
            'affiliate_program_id', 'commission_override', 'upline_levels',
        ]);
    }

    private function normalizeSubjectTitleSnapshot(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return Str::limit($value, 200, '');
    }

    private function shouldDispatch(string $flag): bool
    {
        return (bool) config("affiliates.events.{$flag}", true);
    }
}
