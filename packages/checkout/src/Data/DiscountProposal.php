<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Data;

final readonly class DiscountProposal
{
    public function __construct(
        public string $providerKey,
        public string $candidateKey,
        public int $requestedAmount,
        public ?string $label = null,
        public ?string $code = null,
        public int $priority = 0,
        /** @var array<string, mixed> */
        public array $meta = [],
        /** @var array<string, mixed> Transient provider evidence for commit; not persisted. */
        public array $providerContext = [],
    ) {}

    public function withAllocatedAmount(int $amount): self
    {
        return new self(
            providerKey: $this->providerKey,
            candidateKey: $this->candidateKey,
            requestedAmount: $amount,
            label: $this->label,
            code: $this->code,
            priority: $this->priority,
            meta: $this->meta,
            providerContext: $this->providerContext,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'provider_key' => $this->providerKey,
            'candidate_key' => $this->candidateKey,
            'requested_amount' => $this->requestedAmount,
            'label' => $this->label,
            'code' => $this->code,
            'priority' => $this->priority,
            'meta' => $this->meta,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $arrays
     * @return array<int, self>
     */
    public static function fromArrays(array $arrays): array
    {
        $proposals = [];

        foreach ($arrays as $data) {
            $proposals[] = new self(
                providerKey: (string) ($data['provider_key'] ?? ''),
                candidateKey: (string) ($data['candidate_key'] ?? ''),
                requestedAmount: (int) ($data['requested_amount'] ?? 0),
                label: $data['label'] ?? null,
                code: $data['code'] ?? null,
                priority: (int) ($data['priority'] ?? 0),
                meta: (array) ($data['meta'] ?? []),
            );
        }

        return $proposals;
    }
}
