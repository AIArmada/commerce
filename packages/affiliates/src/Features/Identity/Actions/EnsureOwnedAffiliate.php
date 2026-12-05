<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Actions;

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Identity\Data\OwnedAffiliateData;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use RuntimeException;

final readonly class EnsureOwnedAffiliate
{
    public function handle(Model $owner, OwnedAffiliateData $data): Affiliate
    {
        $connection = (new Affiliate)->getConnection();
        $context = OwnerContext::resolve();
        if (! $owner->exists || $owner->getConnection() !== $connection || $context === null || ! $owner->is($context)
            || $data->identityMarker === [] || mb_trim($data->purpose) === '' || mb_strtolower(mb_trim($data->purpose)) === Affiliate::PURPOSE_GENERAL) {
            throw new InvalidArgumentException('A persisted matching owner and non-commercial identity marker are required.');
        }

        return $connection->transaction(function () use ($owner, $data, $connection): Affiliate {
            $owner->newQuery()->whereKey($owner->getKey())->lockForUpdate()->firstOrFail();
            $existing = $this->find($owner, $data);
            if ($existing !== null) {
                if ($existing->isActive() && ! $existing->isPaused() && ! $existing->isDeactivated()) {
                    $existing->fill([
                        'name' => $data->name,
                        'contact_email' => $data->email,
                        'metadata' => array_replace($existing->metadata ?? [], $data->identityMarker),
                        'purpose' => $data->purpose,
                    ]);
                    if (! $existing->save()) {
                        throw new RuntimeException('Affiliate refresh was vetoed.');
                    }
                }

                return $existing;
            }

            try {
                return $connection->transaction(function () use ($owner, $data): Affiliate {
                    $affiliate = new Affiliate([
                        'code' => $data->code,
                        'name' => $data->name,
                        'description' => $data->description,
                        'status' => Active::class,
                        'commission_type' => CommissionType::Percentage,
                        'commission_rate' => 0,
                        'currency' => (string) config('affiliates.currency.default', 'MYR'),
                        'contact_email' => $data->email,
                        'metadata' => $data->identityMarker,
                        'purpose' => $data->purpose,
                        'activated_at' => now(),
                    ]);
                    $affiliate->assignOwner($owner);
                    if (! $affiliate->save()) {
                        throw new RuntimeException('Affiliate creation was vetoed.');
                    }

                    return $affiliate;
                });
            } catch (QueryException $exception) {
                if ((string) ($exception->errorInfo[0] ?? $exception->getCode()) !== '23505') {
                    throw $exception;
                }

                return $this->find($owner, $data)
                    ?? throw new InvalidArgumentException('The requested affiliate identity collides with an unrelated profile.', 0, $exception);
            }
        });
    }

    private function find(Model $owner, OwnedAffiliateData $data): ?Affiliate
    {
        $config = Affiliate::ownerScopeConfig();

        foreach (Affiliate::forOwner()->where($config->ownerTypeColumn, $owner->getMorphClass())
            ->where($config->ownerIdColumn, $owner->getKey())->where('purpose', $data->purpose)->lockForUpdate()->lazyById(100) as $affiliate) {
            $metadata = $affiliate->metadata ?? [];
            $matched = true;
            foreach ($data->identityMarker as $key => $value) {
                if (! array_key_exists($key, $metadata) || $metadata[$key] !== $value) {
                    $matched = false;

                    break;
                }
            }

            if ($matched && ! $affiliate->isCommercialPurpose()) {
                return $affiliate;
            }
        }

        return null;
    }
}
