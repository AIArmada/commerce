<?php

declare(strict_types=1);

namespace AIArmada\Communications\Drivers\Notifications;

use AIArmada\Communications\Contracts\DestinationProtector;
use AIArmada\Communications\Contracts\DestinationResolver;
use AIArmada\Communications\Data\ResolvedDestinationData;
use AIArmada\Communications\Support\NotifiableRouteResolver;

final class NotifiableDestinationResolver implements DestinationResolver
{
    public function __construct(
        private readonly DestinationProtector $protector,
    ) {}

    public function resolve(mixed $notifiable, string $channel): ?ResolvedDestinationData
    {
        if (! is_object($notifiable)) {
            return null;
        }

        $destination = NotifiableRouteResolver::resolve($notifiable, $channel);

        if ($destination === null) {
            return null;
        }

        return new ResolvedDestinationData(
            destination: $destination,
            channel: $channel,
            ciphertext: $this->protector->encrypt($destination),
            hash: $this->protector->hash($destination),
            hint: $this->protector->hint($destination),
        );
    }
}
