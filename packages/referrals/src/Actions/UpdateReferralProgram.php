<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Actions;

use AIArmada\Referrals\Models\ReferralProgram;
use AIArmada\Referrals\Support\ReferralDatabase;
use AIArmada\Referrals\Support\ReferralProgramAttributeNormalizer;
use AIArmada\Referrals\Support\ReferralProgramGuard;
use LogicException;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class UpdateReferralProgram
{
    use AsAction;

    public function __construct(
        private ReferralProgramAttributeNormalizer $normalizer,
        private ReferralProgramGuard $guard,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function handle(ReferralProgram | string $program, array $attributes): ReferralProgram
    {
        $normalizer = $this->normalizer;

        return ReferralDatabase::connection()->transaction(function () use ($program, $attributes, $normalizer): ReferralProgram {
            $resolved = $this->guard->program($program, lock: true);

            $effective = array_replace($this->currentAttributes($resolved), $attributes);

            if (array_key_exists('name', $attributes) && ! array_key_exists('slug', $attributes)) {
                unset($effective['slug']);
            }

            $resolved->forceFill($normalizer->normalize($effective, forUpdate: true));
            if (! $resolved->save()) {
                throw new LogicException('Referral program update was cancelled.');
            }

            return $resolved;
        });
    }

    /**
     * The stored values an update merges over, read through the model's casts
     * so the normalizer sees the same shapes creation does (arrays for the
     * reward specs, CarbonImmutable for the dates).
     *
     * @return array<string, mixed>
     */
    private function currentAttributes(ReferralProgram $program): array
    {
        return [
            'name' => $program->name,
            'slug' => $program->slug,
            'qualifier_outcome' => $program->qualifier_outcome,
            'invite_expiry_days' => $program->invite_expiry_days,
            'max_invites_per_referrer' => $program->max_invites_per_referrer,
            'max_qualified_per_referrer_per_month' => $program->max_qualified_per_referrer_per_month,
            'referrer_reward' => $program->referrer_reward,
            'referee_reward' => $program->referee_reward,
            'currency' => $program->currency,
            'starts_at' => $program->starts_at,
            'ends_at' => $program->ends_at,
            'metadata' => $program->metadata,
        ];
    }
}
