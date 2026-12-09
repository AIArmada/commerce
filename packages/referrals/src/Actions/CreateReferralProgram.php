<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Referrals\Models\ReferralProgram;
use AIArmada\Referrals\Support\ReferralProgramAttributeNormalizer;
use LogicException;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class CreateReferralProgram
{
    use AsAction;

    public function __construct(private ReferralProgramAttributeNormalizer $normalizer) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function handle(array $attributes): ReferralProgram
    {
        $normalized = $this->normalizer->normalize($attributes);

        $config = OwnerScopeConfigFactory::forModelClass(ReferralProgram::class);

        if ($config->enabled) {
            $owner = OwnerContext::resolveConfigured($config);
            OwnerContext::assertResolvedOrExplicitGlobal($owner);
        } else {
            $owner = null;
        }

        $program = new ReferralProgram;
        $program->forceFill($normalized);

        if ($owner !== null) {
            $program->setAttribute($config->ownerTypeColumn, $owner->getMorphClass());
            $program->setAttribute($config->ownerIdColumn, $owner->getKey());
        }

        if (! $program->save()) {
            throw new LogicException('Referral program creation was cancelled.');
        }

        return $program;
    }
}
