<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Api;

use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class OfflineAdmissionParticipantInput
{
    /**
     * @param  array<string, mixed>|null  $metadata
     * @param  list<array<string, mixed>>  $answers
     */
    public function __construct(
        public string $name,
        public ?string $email = null,
        public ?string $phone = null,
        public ?string $participantType = null,
        public ?string $participantId = null,
        public ?string $relationshipToRegistrant = null,
        public bool $isPurchaser = false,
        public ?array $metadata = null,
        public array $answers = [],
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $id = $data['participant_id'] ?? null;
        if ($id !== null && (! is_string($id) || (mb_trim($id) !== '' && ! Str::isUuid($id)))) {
            throw new InvalidArgumentException('Invalid participant identifier.');
        }

        return new self(
            name: self::stringValue($data['name'] ?? null) ?? '',
            email: self::stringValue($data['email'] ?? null),
            phone: self::stringValue($data['phone'] ?? null),
            participantType: self::stringValue($data['participant_type'] ?? null),
            participantId: self::stringValue($id),
            relationshipToRegistrant: self::stringValue($data['relationship_to_registrant'] ?? null),
            isPurchaser: (bool) ($data['is_purchaser'] ?? false),
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : null,
            answers: is_array($data['answers'] ?? null) ? array_values(array_filter($data['answers'], is_array(...))) : [],
        );
    }

    /** @return array{name: string, is_primary: true, is_purchaser: bool, email?: string, phone?: string, participant_type?: string, participant_id?: string, relationship_to_registrant?: string, metadata?: array<string, mixed>, answers?: list<array<string, mixed>>} */
    public function toArray(): array
    {
        $name = mb_trim($this->name);
        if ($name === '') {
            throw new InvalidArgumentException('A participant name is required.');
        }

        $id = self::stringValue($this->participantId);
        if ($id !== null && ! Str::isUuid($id)) {
            throw new InvalidArgumentException('Invalid participant identifier.');
        }

        $normalized = [
            'name' => mb_substr($name, 0, 150),
            'is_primary' => true,
            'is_purchaser' => $this->isPurchaser,
        ];

        foreach ([
            'email' => $this->email,
            'phone' => $this->phone,
            'participant_type' => $this->participantType,
            'participant_id' => $id,
            'relationship_to_registrant' => $this->relationshipToRegistrant,
        ] as $key => $value) {
            $value = self::stringValue($value);
            if ($value !== null) {
                $normalized[$key] = $key === 'email' ? mb_strtolower($value) : $value;
            }
        }

        if ($this->metadata !== null) {
            $normalized['metadata'] = $this->metadata;
        }

        if ($this->answers !== []) {
            $normalized['answers'] = $this->answers;
        }

        return $normalized;
    }

    private static function stringValue(mixed $value): ?string
    {
        return is_scalar($value) && mb_trim((string) $value) !== '' ? mb_trim((string) $value) : null;
    }
}
