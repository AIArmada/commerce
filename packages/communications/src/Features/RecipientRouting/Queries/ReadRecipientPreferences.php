<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\RecipientRouting\Queries;

use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceKey;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceSnapshot;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationPreference;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use UnexpectedValueException;

final readonly class ReadRecipientPreferences
{
    /** @return list<RecipientPreferenceSnapshot|null> */
    public function handle(string $recipientType, string $recipientId, RecipientPreferenceKey ...$keys): array
    {
        if ($keys === []) {
            return [];
        }

        if (mb_trim($recipientType) === '' || mb_trim($recipientId) === '' || count($keys) > 100) {
            throw new InvalidArgumentException('Preference reads require a recipient and at most 100 exact keys.');
        }

        $rows = CommunicationPreference::forOwner()
            ->where('recipient_type', $recipientType)
            ->where('recipient_id', $recipientId)
            ->where(function (Builder $query) use ($keys): void {
                foreach ($keys as $key) {
                    $query->orWhere(static fn (Builder $match): Builder => $match->where($key->attributes()));
                }
            })
            ->limit(count($keys) + 1)
            ->get();

        if ($rows->count() > count($keys)) {
            throw new UnexpectedValueException('Multiple preferences match the same exact recipient key.');
        }

        $result = [];

        foreach ($keys as $key) {
            $matches = $rows->filter(static fn (CommunicationPreference $row): bool => $row->channel === $key->channel
                && $row->category === $key->category
                && $row->scope_type === $key->scopeType
                && $row->scope_key === $key->scopeKey);

            if ($matches->count() > 1) {
                throw new UnexpectedValueException('Multiple preferences match the same exact recipient key.');
            }

            $row = $matches->first();

            $result[] = $row === null ? null : new RecipientPreferenceSnapshot(
                key: $key,
                timezone: $row->timezone,
                quietHoursStart: $row->quiet_hours_start,
                quietHoursEnd: $row->quiet_hours_end,
                quietHoursTimezone: $row->quiet_hours_timezone,
                enabledAt: $row->enabled_at,
                disabledAt: $row->disabled_at,
                optedInAt: $row->opted_in_at,
                optedOutAt: $row->opted_out_at,
                metadata: $row->metadata ?? [],
            );
        }

        return $result;
    }
}
