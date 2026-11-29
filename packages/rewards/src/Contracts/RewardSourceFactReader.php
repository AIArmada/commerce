<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Contracts;

use AIArmada\Rewards\Data\RewardSourceFact;

/**
 * Truthful source-reader boundary for entitlement evaluation.
 *
 * A null return means "unknown source" and evaluation must refuse it. The
 * default null implementation always returns null; production share/claim
 * adapters arrive after accepted integrations. Tests may supply an explicit
 * fake reader, and must label those readings as fixture evidence — never as
 * source-integration proof.
 */
interface RewardSourceFactReader
{
    public function read(string $sourceBusinessKey): ?RewardSourceFact;

    /**
     * Read a bounded page of source facts in one adapter call.
     *
     * The returned array is keyed by the supplied source business key and
     * carries an explicit null for every unknown key, so callers never infer
     * source absence from a missing array entry.
     *
     * @param  list<string>  $sourceBusinessKeys
     * @return array<string, RewardSourceFact|null>
     */
    public function readMany(array $sourceBusinessKeys): array;
}
