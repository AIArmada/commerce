<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\RecipientRouting\Actions;

use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationPreference;
use AIArmada\Communications\Features\RecipientRouting\Queries\RecipientReferenceGuard;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final readonly class UpdateRecipientLocale
{
    public function __construct(private RecipientReferenceGuard $recipients) {}

    public function handle(Model $recipient, string $locale): bool
    {
        if (mb_trim($locale) === '' || mb_strlen($locale) > 16) {
            throw new InvalidArgumentException('Invalid recipient locale.');
        }

        $connection = (new CommunicationPreference)->getConnection();
        if ($recipient->getConnection() !== $connection) {
            throw new InvalidArgumentException('Recipient and preferences must share a database connection.');
        }

        return $connection->transaction(function () use ($recipient, $locale): bool {
            $recipient = $this->recipients->resolve($recipient, lockForUpdate: true);
            $record = CommunicationPreference::forOwner()
                ->where('recipient_type', $recipient->getMorphClass())
                ->where('recipient_id', $recipient->getKey())
                ->whereNull('channel')
                ->whereNull('category')
                ->whereNull('scope_type')
                ->whereNull('scope_key')
                ->lockForUpdate()
                ->first();

            if ($record === null) {
                return false;
            }

            $record->locale = $locale;
            if (! $record->save()) {
                throw new RuntimeException('Recipient locale save was cancelled.');
            }

            return true;
        });
    }
}
