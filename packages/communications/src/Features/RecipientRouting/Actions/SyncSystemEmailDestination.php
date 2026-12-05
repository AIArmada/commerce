<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\RecipientRouting\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationDestination;
use AIArmada\Communications\Features\RecipientRouting\Queries\RecipientReferenceGuard;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final readonly class SyncSystemEmailDestination
{
    public function __construct(private RecipientReferenceGuard $recipients) {}

    public function handle(Model $recipient, ?string $email, ?CarbonInterface $verifiedAt): void
    {
        $connection = (new CommunicationDestination)->getConnection();
        if ($recipient->getConnection() !== $connection) {
            throw new InvalidArgumentException('Recipient and destinations must share a database connection.');
        }
        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Invalid system email destination.');
        }

        $connection->transaction(function () use ($recipient, $email, $verifiedAt): void {
            $recipient = $this->recipients->resolve($recipient, lockForUpdate: true);
            $query = CommunicationDestination::forOwner()
                ->where('recipient_type', $recipient->getMorphClass())
                ->where('recipient_id', $recipient->getKey())
                ->where('channel', 'email')
                ->where('metadata->source', 'account_email');

            $destination = $email === null ? null : (clone $query)->lockForUpdate()->lazyById(100)->first(
                static fn (CommunicationDestination $record): bool => $record->address === $email,
            );

            if ($email !== null) {
                if ($destination === null) {
                    $destination = new CommunicationDestination;
                    $destination->recipient()->associate($recipient);
                    $destination->channel = 'email';
                    $destination->address = $email;
                    $destination->metadata = ['source' => 'account_email'];
                    $config = CommunicationDestination::ownerScopeConfig();
                    if ($config->enabled) {
                        $owner = OwnerContext::resolveConfigured($config);
                        if ($owner !== null) {
                            $destination->assignOwner($owner);
                        }
                    }
                }

                $destination->status = $verifiedAt === null ? 'inactive' : 'active';
                $destination->verified_at = $verifiedAt?->toImmutable();
                $destination->is_primary = true;
                if (! $destination->save()) {
                    throw new RuntimeException('System email destination save was cancelled.');
                }
                $query->whereKeyNot($destination->getKey());
            }

            foreach ($query->lockForUpdate()->lazyById(100) as $obsolete) {
                if (! $obsolete->delete()) {
                    throw new RuntimeException('System email destination delete was cancelled.');
                }
            }
        });
    }
}
