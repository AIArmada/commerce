<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Queries;

use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class ValidateAffiliateParentAssignment
{
    use AsAction;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function handle(array $data, ?Affiliate $record = null): array
    {
        $parentAffiliateId = $data['parent_affiliate_id'] ?? null;

        if ($parentAffiliateId === null || $parentAffiliateId === '') {
            $data['parent_affiliate_id'] = null;

            return $data;
        }

        if (! is_string($parentAffiliateId) && ! is_int($parentAffiliateId)) {
            throw $this->validationException('Selected parent affiliate is invalid.');
        }

        $parentAffiliateId = (string) $parentAffiliateId;

        if (! Str::isUuid($parentAffiliateId)) {
            throw $this->validationException('Selected parent affiliate is invalid.');
        }

        if ($record instanceof Affiliate && $parentAffiliateId === (string) $record->getKey()) {
            throw $this->validationException('An affiliate cannot be its own parent.');
        }

        $parentAffiliate = $this->resolveParentAffiliate($parentAffiliateId);

        if (! $parentAffiliate->isCommercialPurpose()) {
            throw $this->validationException('Selected parent affiliate is not a commercial profile.');
        }

        if ($record instanceof Affiliate) {
            if (! $record->isCommercialPurpose()) {
                throw $this->validationException('Non-commercial profiles cannot join a downline.');
            }
        }

        $this->ensureNoHierarchyCycle($record, $parentAffiliate);

        $data['parent_affiliate_id'] = (string) $parentAffiliate->getKey();

        return $data;
    }

    private function resolveParentAffiliate(string $parentAffiliateId): Affiliate
    {
        if (! Affiliate::ownerScopeConfig()->enabled) {
            $parentAffiliate = Affiliate::query()->find($parentAffiliateId);

            if ($parentAffiliate instanceof Affiliate) {
                return $parentAffiliate;
            }

            throw $this->validationException('Selected parent affiliate could not be found.');
        }

        try {
            /** @var Affiliate $parentAffiliate */
            $parentAffiliate = OwnerWriteGuard::findOrFailForOwner(
                Affiliate::class,
                $parentAffiliateId,
                includeGlobal: OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal,
                message: 'Selected parent affiliate is not accessible in the current owner scope.',
            );

            return $parentAffiliate;
        } catch (AuthorizationException | InvalidArgumentException | RuntimeException) {
            throw $this->validationException('Selected parent affiliate is not accessible in the current owner scope.');
        }
    }

    private function validationException(string $message): ValidationException
    {
        return ValidationException::withMessages([
            'data.parent_affiliate_id' => $message,
        ]);
    }

    private function ensureNoHierarchyCycle(?Affiliate $record, Affiliate $candidateParent): void
    {
        $current = $candidateParent;
        $visited = [];

        while ($current instanceof Affiliate) {
            $id = (string) $current->getKey();

            if (($record !== null && $id === (string) $record->getKey()) || isset($visited[$id])) {
                throw $this->validationException('Selected parent affiliate would create a hierarchy cycle.');
            }

            $visited[$id] = true;
            $current = $current->parent;
        }
    }
}
