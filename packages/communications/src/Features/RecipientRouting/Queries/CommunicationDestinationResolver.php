<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\RecipientRouting\Queries;

use AIArmada\Communications\Contracts\DestinationProtector;
use AIArmada\Communications\Contracts\DestinationResolver;
use AIArmada\Communications\Data\ResolvedDestinationData;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationDestination;
use AIArmada\Communications\Support\NotifiableRouteResolver;

final class CommunicationDestinationResolver implements DestinationResolver
{
    public function __construct(
        private readonly DestinationProtector $protector,
    ) {}

    public function resolve(mixed $notifiable, string $channel): ?ResolvedDestinationData
    {
        if (! is_object($notifiable)) {
            return null;
        }

        if (method_exists($notifiable, 'getMorphClass') && method_exists($notifiable, 'getKey')) {
            $destination = CommunicationDestination::query()
                ->where('recipient_type', $notifiable->getMorphClass())
                ->where('recipient_id', $notifiable->getKey())
                ->where('channel', $channel)
                ->where('status', 'active')
                ->whereNotNull('address')
                ->orderByDesc('is_primary')
                ->orderByRaw('verified_at DESC NULLS LAST')
                ->orderBy('id')
                ->first();

            if ($destination && $destination->address) {
                return $this->buildResult($destination->address, $channel);
            }
        }

        $address = NotifiableRouteResolver::resolve($notifiable, $channel);

        if ($address === null) {
            return null;
        }

        return $this->buildResult($address, $channel);
    }

    private function buildResult(string $destination, string $channel): ResolvedDestinationData
    {
        return new ResolvedDestinationData(
            destination: $destination,
            channel: $channel,
            ciphertext: $this->protector->encrypt($destination),
            hash: $this->protector->hash($destination),
            hint: $this->protector->hint($destination),
        );
    }
}
