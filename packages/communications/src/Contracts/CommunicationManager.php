<?php

declare(strict_types=1);

namespace AIArmada\Communications\Contracts;

use AIArmada\Communications\Data\CommunicationContextData;

interface CommunicationManager
{
    /**
     * @param  object  $notification  Laravel notification object to dispatch through the managed pipeline.
     */
    public function notify(
        mixed $notifiable,
        object $notification,
        ?CommunicationContextData $context = null,
    ): string;
}
