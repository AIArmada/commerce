<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\RecipientRouting\Actions;

use AIArmada\Communications\Features\RecipientRouting\Data\PushDestinationData;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationDestination;
use AIArmada\Communications\Features\RecipientRouting\Queries\RecipientReferenceGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use RuntimeException;

final readonly class ManagePushDestinations
{
    public function __construct(private RecipientReferenceGuard $recipients, private SaveRecipientDestination $save) {}

    public function findByInstallation(Model $recipient, string $installationId): ?CommunicationDestination
    {
        $recipient = $this->recipients->resolve($recipient);

        return $this->find($recipient, $installationId);
    }

    public function register(Model $recipient, string $installationId, PushDestinationData $data): CommunicationDestination
    {
        return $this->transaction($recipient, function (Model $locked) use ($installationId, $data): CommunicationDestination {
            $destination = $this->find($locked, $installationId);
            $attributes = $this->attributes($data);

            return $destination === null
                ? $this->save->create($locked, [...$attributes, 'channel' => 'push', 'address' => $installationId, 'is_primary' => false])
                : $this->save->update($locked, $destination, [...$attributes, 'is_primary' => false], 'active');
        });
    }

    public function update(Model $recipient, string $installationId, PushDestinationData $data): ?CommunicationDestination
    {
        return $this->transaction($recipient, function (Model $locked) use ($installationId, $data): ?CommunicationDestination {
            $destination = $this->find($locked, $installationId);

            return $destination === null ? null : $this->save->update($locked, $destination, $this->attributes($data), 'active');
        });
    }

    public function deleteByInstallation(Model $recipient, string $installationId): void
    {
        $this->transaction($recipient, function (Model $locked) use ($installationId): void {
            $destination = $this->find($locked, $installationId);
            if ($destination !== null && ! $destination->delete()) {
                throw new RuntimeException('Push destination deletion was cancelled.');
            }
        });
    }

    public function removeById(Model $recipient, string $id): bool
    {
        return $this->transaction($recipient, function (Model $locked) use ($id): bool {
            $destination = $this->query($locked)->whereKey($id)->lockForUpdate()->first();

            return $destination !== null && $destination->delete() === true;
        });
    }

    /** @return Collection<int, CommunicationDestination> */
    public function resolveActive(Model $recipient, bool $recentFirst = false): Collection
    {
        $recipient = $this->recipients->resolve($recipient);
        $query = $this->query($recipient)->where('status', 'active')->orderByDesc('is_primary');
        if ($recentFirst) {
            $query->orderByDesc('last_seen_at');
        }

        return $query->orderBy('id')->get();
    }

    private function find(Model $recipient, string $installationId): ?CommunicationDestination
    {
        if (mb_trim($installationId) === '') {
            throw new InvalidArgumentException('Installation identifier is required.');
        }

        return $this->query($recipient)->lazyById(100)->first(
            static fn (CommunicationDestination $destination): bool => $destination->address === $installationId,
        );
    }

    /** @return Builder<CommunicationDestination> */
    private function query(Model $recipient): Builder
    {
        return CommunicationDestination::forOwner()
            ->where('recipient_type', $recipient->getMorphClass())
            ->where('recipient_id', $recipient->getKey())
            ->where('channel', 'push');
    }

    /** @return array<string, mixed> */
    private function attributes(PushDestinationData $data): array
    {
        if (mb_trim($data->token) === '') {
            throw new InvalidArgumentException('Push token is required.');
        }

        return [
            'external_id' => $data->token,
            'verified_at' => now(),
            'platform' => $data->platform,
            'app_version' => $data->appVersion,
            'device_label' => $data->deviceLabel,
            'locale' => $data->locale,
            'timezone' => $data->timezone,
            'last_seen_at' => $data->lastSeenAt ?? now(),
        ];
    }

    /**
     * @template T
     * @param callable(Model): T $operation
     * @return T
     */
    private function transaction(Model $recipient, callable $operation): mixed
    {
        $connection = (new CommunicationDestination)->getConnection();
        if ($recipient->getConnection() !== $connection) {
            throw new InvalidArgumentException('Recipient and destinations must share a database connection.');
        }

        return $connection->transaction(fn () => $operation($this->recipients->resolve($recipient, lockForUpdate: true)));
    }
}
