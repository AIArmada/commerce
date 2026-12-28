<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Events\ConversionEvidenceClaimChanged;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimAccess;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimAction;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimRecord;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaims;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventEvidenceVerifier;
use AIArmada\Affiliates\Features\Attribution\Models\ConversionEvidenceClaim;
use AIArmada\Affiliates\Features\Attribution\Models\ConversionEvidenceClaimEvent;
use AIArmada\Affiliates\Features\Attribution\Models\ConversionEvidenceClaimNotification;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class ManageConversionEvidenceClaims implements ConversionEvidenceClaims
{
    public function submit(string $scopeReference, string $externalReference, string $eventType, int $reportedMinor, string $currency, string $evidenceReference, string $submissionReference, CarbonImmutable $responseDeadline): ConversionEvidenceClaimRecord
    {
        $owner = $this->owner();
        $actor = $this->actor($scopeReference, 'submit', null);
        foreach ([$externalReference, $evidenceReference, $submissionReference] as $reference) {
            $this->reference($reference);
        }
        $this->reference($eventType, 64);

        if ($reportedMinor < 0 || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new InvalidArgumentException('Invalid reported amount or currency.');
        }

        $deadline = $responseDeadline->utc()->startOfSecond();
        $key = $this->hash([$owner?->getMorphClass(), $owner?->getKey(), $scopeReference, $actor, $submissionReference]);
        $terms = $this->hash([$externalReference, $eventType, $reportedMinor, $currency, $evidenceReference, $deadline->toISOString()]);

        return $this->transaction(function () use ($owner, $actor, $scopeReference, $externalReference, $eventType, $reportedMinor, $currency, $evidenceReference, $deadline, $key, $terms): ConversionEvidenceClaimRecord {
            $query = $this->claims($owner, $scopeReference);
            $claim = (clone $query)->where('submission_key', $key)->first();

            if ($claim === null) {
                if ($deadline <= CarbonImmutable::now()) {
                    throw new InvalidArgumentException('Response deadline must be in the future.');
                }

                $claim = $query->firstOrCreate(['submission_key' => $key], [
                    'owner_type' => $owner?->getMorphClass(),
                    'owner_id' => $owner?->getKey(),
                    'scope_reference' => $scopeReference,
                    'claimant_reference' => $actor,
                    'external_reference' => $externalReference,
                    'event_type' => $eventType,
                    'reported_minor' => $reportedMinor,
                    'currency' => $currency,
                    'terms_hash' => $terms,
                    'response_deadline' => $deadline,
                ]);
            }

            if (! $claim->exists || ! hash_equals($claim->terms_hash, $terms)) {
                throw new InvalidArgumentException('Claim submission was cancelled or conflicts with existing terms.');
            }

            if ($claim->wasRecentlyCreated) {
                $this->append($claim, 1, 'submit', $key, $terms, $actor, 'pending', $evidenceReference);
            }

            $submission = $this->events($claim)->where('version', 1)->firstOrFail();

            return $this->record($claim, $submission);
        });
    }

    public function read(string $scopeReference, string $claimId): ConversionEvidenceClaimRecord
    {
        $claim = $this->find($scopeReference, $claimId);
        $this->actor($scopeReference, 'read', $claim->claimant_reference);

        return $this->record($claim, $this->latest($claim));
    }

    public function listOwn(string $scopeReference, ?string $afterId = null, int $limit = 50): array
    {
        $actor = $this->actor($scopeReference, 'list_own', null);

        return $this->page($scopeReference, $this->claims($this->owner(), $scopeReference)->where('claimant_reference', $actor), $afterId, $limit);
    }

    public function listForScope(string $scopeReference, ?string $afterId = null, int $limit = 50): array
    {
        $this->actor($scopeReference, 'list_scope', null);

        return $this->page($scopeReference, $this->claims($this->owner(), $scopeReference), $afterId, $limit);
    }

    /**
     * @param  Builder<ConversionEvidenceClaim>  $query
     * @return list<ConversionEvidenceClaimRecord>
     */
    private function page(string $scopeReference, Builder $query, ?string $afterId, int $limit): array
    {
        if ($limit < 1 || $limit > 100 || ($afterId !== null && ! Str::isUuid($afterId))) {
            throw new InvalidArgumentException('Invalid claim page.');
        }

        if ($afterId !== null) {
            $query->where('id', '>', $afterId);
        }

        $claims = $query->orderBy('id')->limit($limit)->get();
        $first = $claims->first();

        if (! $first instanceof ConversionEvidenceClaim) {
            return [];
        }

        foreach ($claims as $claim) {
            $this->actor($scopeReference, 'read', $claim->claimant_reference);
        }

        $latestEvents = ConversionEvidenceClaimEvent::query()
            ->whereIn('claim_id', $claims->modelKeys())
            ->where('owner_type', $first->owner_type)
            ->where('owner_id', $first->owner_id)
            ->selectRaw('DISTINCT ON (claim_id) *')
            ->orderBy('claim_id')
            ->orderByDesc('version')
            ->get()
            ->keyBy('claim_id');

        return array_values($claims->map(function (ConversionEvidenceClaim $claim) use ($latestEvents): ConversionEvidenceClaimRecord {
            $event = $latestEvents->get((string) $claim->id);

            if (! $event instanceof ConversionEvidenceClaimEvent) {
                throw (new ModelNotFoundException)->setModel(ConversionEvidenceClaimEvent::class, [$claim->id]);
            }

            return $this->record($claim, $event);
        })->all());
    }

    public function history(string $scopeReference, string $claimId): array
    {
        $claim = $this->find($scopeReference, $claimId);
        $this->actor($scopeReference, 'read', $claim->claimant_reference);

        return array_values($this->events($claim)->orderBy('version')->get()->map(fn (ConversionEvidenceClaimEvent $event): ConversionEvidenceClaimRecord => $this->record($claim, $event))->all());
    }

    public function admissibleEvidence(
        string $claimId,
        string $externalReference,
        string $eventType,
        string $currency,
        int $verifiedMinor,
        ?string $claimantReference = null,
        ?string $scopeReference = null,
    ): ?ConversionEvidenceClaimRecord {
        if (! Str::isUuid($claimId)
            || $verifiedMinor < 0
            || $claimantReference === null
            || $claimantReference === ''
            || $scopeReference === null
            || $scopeReference === ''
            || preg_match('/^[A-Z]{3}$/D', mb_strtoupper($currency)) !== 1) {
            return null;
        }

        $owner = $this->owner();
        $claimQuery = ConversionEvidenceClaim::query()->withoutOwnerScope()->whereKey($claimId);

        if ($owner === null) {
            $claimQuery->whereNull('owner_type')->whereNull('owner_id');
        } else {
            $claimQuery->where('owner_type', $owner->getMorphClass())->where('owner_id', $owner->getKey());
        }

        $claim = $claimQuery->first();

        if (! $claim instanceof ConversionEvidenceClaim
            || $claim->scope_reference !== $scopeReference
            || $claim->claimant_reference !== $claimantReference
            || $claim->external_reference !== $externalReference
            || $claim->event_type !== $eventType
            || mb_strtoupper((string) $claim->currency) !== mb_strtoupper($currency)) {
            return null;
        }

        $latest = $this->events($claim)->orderByDesc('version')->first();

        if (! $latest instanceof ConversionEvidenceClaimEvent
            || $latest->status !== 'corroborated'
            || $latest->action !== 'corroborate'
            || $latest->verified_revenue_minor !== $verifiedMinor
            || $latest->verified_evidence_hash === null) {
            return null;
        }

        return $this->record($claim, $latest);
    }

    public function transition(string $scopeReference, string $claimId, ConversionEvidenceClaimAction $action, string $actionReference, int $expectedVersion, ?string $evidenceReference = null, ?string $reasonCode = null, ?CarbonImmutable $appealDeadline = null): ConversionEvidenceClaimRecord
    {
        $claim = $this->find($scopeReference, $claimId);
        $actor = $this->actor($scopeReference, $action->value, $claim->claimant_reference);

        if ($expectedVersion < 1) {
            throw new InvalidArgumentException('Claim version must be positive.');
        }

        $this->reference($actionReference);
        if ($evidenceReference !== null) {
            $this->reference($evidenceReference);
        }
        if ($reasonCode !== null) {
            $this->reference($reasonCode, 64);
        }

        $deadline = $appealDeadline?->utc()->startOfSecond();
        $key = $this->hash([$actor, $actionReference]);
        $terms = $this->hash([$action->value, $expectedVersion, $evidenceReference, $reasonCode, $deadline?->toISOString()]);
        $verifiedMinor = null;
        $verifiedHash = null;

        if ($action === ConversionEvidenceClaimAction::Corroborate && ! $this->events($claim)->where('action_reference', $key)->exists()) {
            if ($actor === $claim->claimant_reference || $this->events($claim)->where('actor_reference', $actor)->whereIn('action', ['merchant_confirm', 'merchant_dispute'])->exists() || ! app()->bound(MerchantEventEvidenceVerifier::class)) {
                throw new AuthorizationException('Independent evidence review is unavailable.');
            }

            $evidence = app(MerchantEventEvidenceVerifier::class)->verify($scopeReference, $claim->external_reference, $claim->event_type);

            if ($evidence === null || $evidence->scopeReference !== $scopeReference || $evidence->externalReference !== $claim->external_reference
                || $evidence->eventType !== $claim->event_type || mb_strtoupper($evidence->currency) !== $claim->currency
                || $evidence->revenueMinor < 0 || mb_trim($evidence->provider) === '' || mb_trim($evidence->providerEventId) === ''
                || $evidence->occurredAt > CarbonImmutable::now()) {
                throw new InvalidArgumentException('Independent evidence does not match the claim.');
            }

            $evidence->assertAllocation();
            $verifiedMinor = $evidence->revenueMinor;
            $verifiedHash = $this->hash([$evidence->identityKey(), $evidence->identityTermsHash()]);
        }

        return $this->transaction(function () use ($scopeReference, $claimId, $action, $actor, $key, $terms, $expectedVersion, $evidenceReference, $reasonCode, $deadline, $verifiedMinor, $verifiedHash): ConversionEvidenceClaimRecord {
            $claim = $this->claims($this->owner(), $scopeReference)->whereKey($claimId)->lockForUpdate()->firstOrFail();

            if ($actor !== $this->actor($scopeReference, $action->value, $claim->claimant_reference)) {
                throw new AuthorizationException('Claim actor changed before review.');
            }

            $current = $this->latest($claim);
            $replay = $this->events($claim)->where('action_reference', $key)->first();
            if ($replay !== null) {
                if (! hash_equals($replay->terms_hash, $terms)) {
                    throw new InvalidArgumentException('Claim action reference is already bound to different terms.');
                }

                return $this->record($claim, $replay);
            }

            if ($current->version !== $expectedVersion) {
                throw new InvalidArgumentException('Claim version has changed.');
            }

            $status = $this->nextStatus($claim, $current, $action, $actor, $evidenceReference, $reasonCode, $deadline, $verifiedHash);

            return $this->record($claim, $this->append($claim, $current->version + 1, $action->value, $key, $terms, $actor, $status, $evidenceReference, $reasonCode, $deadline, $verifiedMinor, $verifiedHash));
        });
    }

    private function nextStatus(ConversionEvidenceClaim $claim, ConversionEvidenceClaimEvent $current, ConversionEvidenceClaimAction $action, string $actor, ?string $evidence, ?string $reason, ?CarbonImmutable $deadline, ?string $verifiedHash): string
    {
        $now = CarbonImmutable::now();
        $claimantAction = in_array($action, [ConversionEvidenceClaimAction::ProvideEvidence, ConversionEvidenceClaimAction::Appeal], true);
        if ($claimantAction !== ($actor === $claim->claimant_reference)) {
            throw new AuthorizationException('Claimant and reviewer roles must remain separate.');
        }

        $merchantActions = ['merchant_confirm', 'merchant_dispute'];
        $reviewActions = ['request_evidence', 'corroborate', 'reject'];
        $merchant = in_array($action->value, $merchantActions, true);
        if (($merchant || in_array($action->value, $reviewActions, true))
            && $this->events($claim)->where('actor_reference', $actor)->whereIn('action', $merchant ? $reviewActions : $merchantActions)->exists()) {
            throw new AuthorizationException('Merchant response and independent review must remain separate.');
        }

        if (in_array($action->value, $reviewActions, true)) {
            $this->assertIndependentAppealReviewer($claim, $actor);
        }

        $closed = in_array($current->status, ['corroborated', 'rejected'], true);
        if ($action === ConversionEvidenceClaimAction::Appeal) {
            if (! $closed || $current->appeal_deadline === null || $current->appeal_deadline <= $now || $evidence === null || $reason === null || $deadline !== null) {
                throw new InvalidArgumentException('Claim is not eligible for appeal.');
            }

            return 'appealed';
        }

        if ($closed) {
            throw new InvalidArgumentException('Closed claims require an appeal before further review.');
        }

        if ($merchant && ($claim->response_deadline <= $now || $evidence === null)) {
            throw new InvalidArgumentException('Merchant response requires evidence within the response period.');
        }

        if (in_array($action, [ConversionEvidenceClaimAction::Corroborate, ConversionEvidenceClaimAction::Reject], true)) {
            if ($deadline === null || $deadline <= $now || $reason === null || ($action === ConversionEvidenceClaimAction::Corroborate && $verifiedHash === null)) {
                throw new InvalidArgumentException('Resolution requires a reason, future appeal deadline and independent evidence for corroboration.');
            }
        } elseif ($deadline !== null) {
            throw new InvalidArgumentException('Only a resolution may set an appeal deadline.');
        }

        if ($merchant && in_array($current->status, ['evidence_requested', 'appealed'], true)) {
            return $current->status;
        }

        if ($action === ConversionEvidenceClaimAction::ProvideEvidence && ($current->status !== 'evidence_requested' || $evidence === null)) {
            throw new InvalidArgumentException('Additional evidence requires an outstanding evidence request.');
        }

        if ($action === ConversionEvidenceClaimAction::RequestEvidence && $reason === null) {
            throw new InvalidArgumentException('Evidence request requires a reason.');
        }

        return match ($action) {
            ConversionEvidenceClaimAction::MerchantConfirm => 'merchant_confirmed',
            ConversionEvidenceClaimAction::MerchantDispute => 'merchant_disputed',
            ConversionEvidenceClaimAction::RequestEvidence => 'evidence_requested',
            ConversionEvidenceClaimAction::ProvideEvidence => 'pending',
            ConversionEvidenceClaimAction::Corroborate => 'corroborated',
            ConversionEvidenceClaimAction::Reject => 'rejected',
        };
    }

    private function assertIndependentAppealReviewer(ConversionEvidenceClaim $claim, string $actor): void
    {
        $appeal = $this->events($claim)->where('action', 'appeal')->orderByDesc('version')->first();

        if ($appeal === null) {
            return;
        }

        $previousResolution = $this->events($claim)->where('version', '<', $appeal->version)
            ->whereIn('action', ['corroborate', 'reject'])->orderByDesc('version')->first();

        if ($previousResolution !== null && $previousResolution->actor_reference === $actor) {
            throw new AuthorizationException('An appeal requires a reviewer independent of the previous resolution.');
        }
    }

    private function append(ConversionEvidenceClaim $claim, int $version, string $action, string $key, string $terms, string $actor, string $status, ?string $evidence = null, ?string $reason = null, ?CarbonImmutable $deadline = null, ?int $verifiedMinor = null, ?string $verifiedHash = null): ConversionEvidenceClaimEvent
    {
        $event = $this->events($claim)->create([
            'claim_id' => $claim->id,
            'owner_type' => $claim->owner_type,
            'owner_id' => $claim->owner_id,
            'version' => $version,
            'action_reference' => $key,
            'terms_hash' => $terms,
            'action' => $action,
            'actor_reference' => $actor,
            'status' => $status,
            'evidence_reference' => $evidence,
            'reason_code' => $reason,
            'appeal_deadline' => $deadline,
            'verified_revenue_minor' => $verifiedMinor,
            'verified_evidence_hash' => $verifiedHash,
        ]);

        if (! $event->exists) {
            throw new RuntimeException('Claim evidence event was cancelled.');
        }

        $notification = ConversionEvidenceClaimNotification::query()->create([
            'event_id' => $event->id,
            'claim_id' => $claim->id,
            'owner_type' => $claim->owner_type,
            'owner_id' => $claim->owner_id,
            'scope_reference' => $claim->scope_reference,
            'version' => $version,
            'action' => $action,
            'status' => $status,
        ]);

        if (! $notification->exists) {
            throw new RuntimeException('Claim notification persistence was cancelled.');
        }

        ConversionEvidenceClaimChanged::dispatch(
            $claim->id,
            $claim->owner_type,
            $claim->owner_id,
            $claim->scope_reference,
            $version,
            $action,
            $status,
        );

        return $event;
    }

    private function record(ConversionEvidenceClaim $claim, ConversionEvidenceClaimEvent $event): ConversionEvidenceClaimRecord
    {
        return new ConversionEvidenceClaimRecord(
            $claim->id,
            $claim->scope_reference,
            $claim->external_reference,
            $claim->event_type,
            $claim->reported_minor,
            $claim->currency,
            $event->status,
            $event->version,
            $claim->response_deadline,
            $event->appeal_deadline,
            $event->verified_revenue_minor,
            $event->verified_evidence_hash,
            $event->action,
            $event->actor_reference,
            $event->evidence_reference,
            $event->reason_code,
            $event->created_at,
        );
    }

    private function latest(ConversionEvidenceClaim $claim): ConversionEvidenceClaimEvent
    {
        return $this->events($claim)->orderByDesc('version')->firstOrFail();
    }

    private function find(string $scope, string $id): ConversionEvidenceClaim
    {
        $this->reference($scope);
        $owner = $this->owner();

        if (! Str::isUuid($id)) {
            throw (new ModelNotFoundException)->setModel(ConversionEvidenceClaim::class, [$id]);
        }

        return $this->claims($owner, $scope)->whereKey($id)->firstOrFail();
    }

    private function owner(): ?Model
    {
        $owner = OwnerContext::resolveConfigured(OwnerScopeConfigFactory::fromConfig('affiliates.owner'));
        OwnerContext::assertResolvedOrExplicitGlobal($owner);

        return $owner;
    }

    /** @return Builder<ConversionEvidenceClaim> */
    private function claims(?Model $owner, string $scope): Builder
    {
        return ConversionEvidenceClaim::query()->where('owner_type', $owner?->getMorphClass())->where('owner_id', $owner?->getKey())->where('scope_reference', $scope);
    }

    /** @return Builder<ConversionEvidenceClaimEvent> */
    private function events(ConversionEvidenceClaim $claim): Builder
    {
        return ConversionEvidenceClaimEvent::query()->where('owner_type', $claim->owner_type)->where('owner_id', $claim->owner_id)->where('claim_id', $claim->id);
    }

    private function actor(string $scope, string $operation, ?string $claimant): string
    {
        $this->reference($scope);
        $actor = app()->bound(ConversionEvidenceClaimAccess::class) ? app(ConversionEvidenceClaimAccess::class)->actorReference($scope, $operation, $claimant) : null;

        if ($actor === null) {
            throw new AuthorizationException('Claim access requires host-authorized actor and scope.');
        }

        $this->reference($actor);

        return $actor;
    }

    private function reference(string $value, int $max = 191): void
    {
        if ($value === '' || $value !== mb_trim($value) || mb_strlen($value) > $max || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException('Invalid opaque claim reference.');
        }
    }

    /** @param list<mixed> $terms */
    private function hash(array $terms): string
    {
        return hash('sha256', json_encode($terms, JSON_THROW_ON_ERROR));
    }

    /** @param callable(): ConversionEvidenceClaimRecord $callback */
    private function transaction(callable $callback): ConversionEvidenceClaimRecord
    {
        $connection = (new ConversionEvidenceClaim)->getConnection();
        if ((new ConversionEvidenceClaimEvent)->getConnection() !== $connection || (new ConversionEvidenceClaimNotification)->getConnection() !== $connection) {
            throw new RuntimeException('Claim history requires a shared connection.');
        }

        return $connection->transaction(fn (): ConversionEvidenceClaimRecord => $callback(), attempts: 3);
    }
}
