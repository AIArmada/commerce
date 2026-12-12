<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Registrations\Data;

use InvalidArgumentException;

final readonly class RegistrationCheckoutMetadata
{
    /** @param  array<array-key, mixed>  $agreement */
    public function __construct(public string $batchId, public array $agreement)
    {
        if (mb_trim($batchId) === '' || mb_strlen($batchId) > 255) {
            throw new InvalidArgumentException('A nonempty checkout batch identifier is required.');
        }

        foreach (array_keys($agreement) as $key) {
            if (! is_string($key) || mb_trim($key) === '') {
                throw new InvalidArgumentException('Agreement evidence must use named keys.');
            }
        }
    }
}
