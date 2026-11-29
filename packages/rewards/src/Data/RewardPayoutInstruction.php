<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Data;

use InvalidArgumentException;

final readonly class RewardPayoutInstruction
{
    /**
     * @param  array<string, mixed>  $payeeSnapshot
     * @param  array<string, mixed>|null  $evidence
     */
    public function __construct(
        public string $id,
        public string $awardId,
        public string $programId,
        public string $payeeId,
        public string $currency,
        public int $amountMinor,
        public int $feeMinor,
        public string $feePayer,
        public string $processor,
        public string $operationKey,
        public string $firstReference,
        public array $payeeSnapshot,
        public string $status,
        public ?string $externalPayoutId = null,
        public ?string $externalReferenceId = null,
        public ?string $externalProvider = null,
        public ?string $providerReference = null,
        public ?string $failureCode = null,
        public ?array $evidence = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toSnapshot(): array
    {
        return [
            'id' => $this->id,
            'awardId' => $this->awardId,
            'programId' => $this->programId,
            'payeeId' => $this->payeeId,
            'currency' => $this->currency,
            'amountMinor' => $this->amountMinor,
            'feeMinor' => $this->feeMinor,
            'feePayer' => $this->feePayer,
            'processor' => $this->processor,
            'operationKey' => $this->operationKey,
            'firstReference' => $this->firstReference,
            'payeeSnapshot' => $this->payeeSnapshot,
            'status' => $this->status,
            'externalPayoutId' => $this->externalPayoutId,
            'externalReferenceId' => $this->externalReferenceId,
            'externalProvider' => $this->externalProvider,
            'providerReference' => $this->providerReference,
            'failureCode' => $this->failureCode,
            'evidence' => $this->evidence,
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public static function fromSnapshot(array $snapshot): self
    {
        foreach (['id', 'awardId', 'programId', 'payeeId', 'currency', 'feePayer', 'processor', 'operationKey', 'firstReference', 'status'] as $key) {
            if (! is_string($snapshot[$key] ?? null) || $snapshot[$key] === '') {
                throw new InvalidArgumentException("Frozen payout instruction [{$key}] is missing.");
            }
        }

        if (! is_int($snapshot['amountMinor'] ?? null) || ! is_int($snapshot['feeMinor'] ?? null)) {
            throw new InvalidArgumentException('Frozen payout instruction amounts are missing.');
        }

        if (! is_array($snapshot['payeeSnapshot'] ?? null)) {
            throw new InvalidArgumentException('Frozen payout instruction payee snapshot is missing.');
        }

        foreach (['externalPayoutId', 'externalReferenceId', 'externalProvider', 'providerReference', 'failureCode'] as $key) {
            if (($snapshot[$key] ?? null) !== null && ! is_string($snapshot[$key])) {
                throw new InvalidArgumentException("Frozen payout instruction [{$key}] must be a string or null.");
            }
        }

        if (($snapshot['evidence'] ?? null) !== null && ! is_array($snapshot['evidence'])) {
            throw new InvalidArgumentException('Frozen payout instruction evidence must be an array or null.');
        }

        return new self(
            id: $snapshot['id'],
            awardId: $snapshot['awardId'],
            programId: $snapshot['programId'],
            payeeId: $snapshot['payeeId'],
            currency: $snapshot['currency'],
            amountMinor: $snapshot['amountMinor'],
            feeMinor: $snapshot['feeMinor'],
            feePayer: $snapshot['feePayer'],
            processor: $snapshot['processor'],
            operationKey: $snapshot['operationKey'],
            firstReference: $snapshot['firstReference'],
            payeeSnapshot: $snapshot['payeeSnapshot'],
            status: $snapshot['status'],
            externalPayoutId: $snapshot['externalPayoutId'] ?? null,
            externalReferenceId: $snapshot['externalReferenceId'] ?? null,
            externalProvider: $snapshot['externalProvider'] ?? null,
            providerReference: $snapshot['providerReference'] ?? null,
            failureCode: $snapshot['failureCode'] ?? null,
            evidence: $snapshot['evidence'] ?? null,
        );
    }
}
