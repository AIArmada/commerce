<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Support;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class VerifiedReferralContacts
{
    public function __construct(private ReferralContactNormalizer $normalizer) {}

    /** @return list<string> */
    public function hashes(Model $actor): array
    {
        $hashes = [];

        foreach (['email', 'phone'] as $field) {
            $contact = $actor->getAttribute($field);

            if ($actor->getAttribute($field . '_verified_at') === null || ! is_string($contact) || mb_trim($contact) === '') {
                continue;
            }

            try {
                $hashes[] = $this->normalizer->hash($contact);
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return array_values(array_unique($hashes));
    }
}
