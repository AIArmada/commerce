<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Api;

use InvalidArgumentException;

final readonly class AdmissionCheckoutRequest
{
    public ?string $discountCode;

    public ?string $idempotencyKey;

    /**
     * @param  array<int, array<string, mixed>>  $participants
     * @param  array<string, mixed>  $agreement
     */
    public function __construct(
        public int $quantity,
        public array $participants,
        public array $agreement = [],
        ?string $discountCode = null,
        ?string $idempotencyKey = null,
    ) {
        if ($quantity < 1 || count($participants) !== $quantity) {
            throw new InvalidArgumentException('Each ticket must have one participant in this checkout.');
        }

        $code = $discountCode === null ? '' : mb_strtoupper(mb_trim($discountCode));
        $this->discountCode = $code === '' ? null : $code;

        if ($idempotencyKey !== null) {
            $idempotencyKey = mb_trim($idempotencyKey);

            if ($idempotencyKey === '' || mb_strlen($idempotencyKey) > 255) {
                throw new InvalidArgumentException('The checkout idempotency key must contain between 1 and 255 characters.');
            }
        }

        $this->idempotencyKey = $idempotencyKey;
    }

    public function fingerprint(string $eventId, string $ticketTypeId, string $currency): string
    {
        return hash('sha256', json_encode($this->canonicalize([
            'event_id' => $eventId,
            'ticket_type_id' => $ticketTypeId,
            'quantity' => $this->quantity,
            'participants' => $this->participants,
            'agreement' => $this->agreement,
            'discount_code' => $this->discountCode,
            'currency' => $currency,
        ]), JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private function canonicalize(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalize($item);
            }
        }

        return $value;
    }
}
