<?php

declare(strict_types=1);

namespace AIArmada\Links\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Links\Contracts\BotDetectorInterface;
use AIArmada\Links\Contracts\UserAgentParserInterface;
use AIArmada\Links\Events\LinkClicked;
use AIArmada\Links\Events\LinkClickRecorded;
use AIArmada\Links\Exceptions\LinkUnavailableException;
use AIArmada\Links\Models\Link;
use AIArmada\Links\Models\LinkClick;
use AIArmada\Links\Support\LinkAttributes;
use AIArmada\Links\Support\LinkOwnerResolution;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class RecordLinkClick
{
    use AsAction;

    public function __construct(
        private readonly UserAgentParserInterface $userAgentParser,
        private readonly BotDetectorInterface $botDetector,
    ) {}

    /**
     * @param  array<string, mixed>  $context  Explicit click context. Missing values fall back to the current request.
     */
    public function handle(Link $link, array $context = [], ?LinkOwnerResolution $ownerResolution = null): ?LinkClick
    {
        $userAgent = $this->stringValue($context['user_agent'] ?? null) ?? $this->requestUserAgent();
        $userAgent = $userAgent === null ? null : mb_substr($userAgent, 0, 4096);
        $trackingEnabled = (bool) config('links.features.tracking.user_agent.enabled', true);
        $parsed = $trackingEnabled ? $this->userAgentParser->parse($userAgent) : [];
        $isBot = ($parsed['is_bot'] ?? false) || $this->botDetector->isBot($userAgent);

        $record = ! $isBot || (bool) config('links.features.tracking.bots.record', true);

        $click = new LinkClick([
            'link_id' => (string) $link->getKey(),
            'subject_type' => $this->nullableIdentity($link->subject_type),
            'subject_id' => $this->nullableIdentity($link->subject_id),
            'occurred_at' => CarbonImmutable::now(),
            'ip_address' => $this->resolveIpAddress($context),
            'user_agent' => $trackingEnabled && (bool) config('links.features.tracking.user_agent.store_raw', true) ? $userAgent : null,
            'device_type' => $this->boundedString($parsed['device_type'] ?? null, 255),
            'device_brand' => $this->boundedString($parsed['device_brand'] ?? null, 255),
            'device_model' => $this->boundedString($parsed['device_model'] ?? null, 255),
            'browser' => $this->boundedString($parsed['browser'] ?? null, 255),
            'browser_version' => $this->boundedString($parsed['browser_version'] ?? null, 50),
            'os' => $this->boundedString($parsed['os'] ?? null, 255),
            'os_version' => $this->boundedString($parsed['os_version'] ?? null, 50),
            'is_bot' => $isBot,
            'referrer' => $this->stringValue($context['referrer'] ?? null) ?? $this->requestReferrer(),
            'utm_source' => $this->utmValue($context, 'utm_source'),
            'utm_medium' => $this->utmValue($context, 'utm_medium'),
            'utm_campaign' => $this->utmValue($context, 'utm_campaign'),
            'utm_content' => $this->utmValue($context, 'utm_content'),
            'utm_term' => $this->utmValue($context, 'utm_term'),
            'properties' => $this->propertiesValue($context),
            'owner_type' => $this->nullableIdentity($link->owner_type),
            'owner_id' => $this->nullableIdentity($link->owner_id),
        ]);

        $resolution = $ownerResolution ?? app(ResolveLink::class)->resolveOwner($link);

        if (! $resolution->valid) {
            throw new LinkUnavailableException('owner_unknown');
        }

        $owner = $resolution->owner;
        $recordedLink = null;
        $counted = ! $isBot || (bool) config('links.features.tracking.bots.count', false);

        OwnerContext::withOwner($owner, function () use ($click, $link, $isBot, $record, $counted, &$recordedLink): void {
            $link->getConnection()->transaction(function () use ($click, $link, $isBot, $record, $counted, &$recordedLink): void {
                $needsLock = $link->max_clicks !== null;
                $lockedQuery = $link->newQuery()->withoutOwnerScope()->whereKey($link->getKey());

                if ($needsLock) {
                    $lockedQuery->lockForUpdate();
                }

                $locked = $lockedQuery->first();

                if ($locked !== null && ! $needsLock && $locked->max_clicks !== null) {
                    $needsLock = true;
                    $locked = $link->newQuery()->withoutOwnerScope()->whereKey($link->getKey())->lockForUpdate()->first();
                }

                if ($locked === null) {
                    throw new LinkUnavailableException('link_unknown');
                }

                if (! $this->sameIdentity($locked->owner_type, $link->owner_type)
                    || ! $this->sameIdentity($locked->owner_id, $link->owner_id)) {
                    throw new LinkUnavailableException('owner_changed');
                }

                if ($locked->slug !== $link->slug
                    || $locked->slug_prefix !== $link->slug_prefix
                    || $locked->require_signature !== $link->require_signature
                    || $locked->click_reference_parameter !== $link->click_reference_parameter
                    || ! $this->sameIdentity($locked->subject_type, $link->subject_type)
                    || ! $this->sameIdentity($locked->subject_id, $link->subject_id)) {
                    throw new LinkUnavailableException('link_changed');
                }

                $reason = match (true) {
                    $locked->deactivated_at !== null => 'deactivated',
                    $locked->isExpired() => 'expired',
                    $locked->hasReachedClickLimit() => 'limit_reached',
                    default => null,
                };

                if ($reason !== null) {
                    throw new LinkUnavailableException($reason);
                }

                if (! $record) {
                    $link->setRawAttributes($locked->getAttributes(), true);

                    return;
                }

                $click->subject_type = $this->nullableIdentity($locked->subject_type);
                $click->subject_id = $this->nullableIdentity($locked->subject_id);
                $click->setConnection($locked->getConnectionName());
                if (! $click->save()) {
                    throw new RuntimeException('Link click recording was cancelled.');
                }

                $occurredAt = $click->occurred_at ?? CarbonImmutable::now();

                if ($needsLock) {
                    $locked->total_clicks++;

                    if (! $isBot) {
                        $locked->human_clicks++;
                    }

                    if ($counted) {
                        $locked->counted_clicks++;
                    }

                    if ($locked->first_clicked_at === null || $locked->first_clicked_at->greaterThan($occurredAt)) {
                        $locked->first_clicked_at = $occurredAt;
                    }

                    if ($locked->last_clicked_at === null || $locked->last_clicked_at->lessThan($occurredAt)) {
                        $locked->last_clicked_at = $occurredAt;
                    }

                    if (! $locked->save()) {
                        throw new RuntimeException('Link click counter persistence was cancelled.');
                    }
                } else {
                    $occurredAtValue = $occurredAt->format('Y-m-d H:i:s.uP');
                    $updated = $locked->newQueryWithoutScopes()->whereKey($locked->getKey())->update([
                        'total_clicks' => DB::raw('total_clicks + 1'),
                        'human_clicks' => DB::raw('human_clicks + ' . ($isBot ? 0 : 1)),
                        'counted_clicks' => DB::raw('counted_clicks + ' . ($counted ? 1 : 0)),
                    ]);

                    if ($updated !== 1) {
                        throw new LinkUnavailableException('link_changed');
                    }

                    $locked->newQueryWithoutScopes()
                        ->whereKey($locked->getKey())
                        ->where(static function (Builder $query) use ($occurredAtValue): void {
                            $query->whereNull('first_clicked_at')->orWhere('first_clicked_at', '>', $occurredAtValue);
                        })
                        ->update(['first_clicked_at' => $occurredAtValue]);

                    $locked->newQueryWithoutScopes()
                        ->whereKey($locked->getKey())
                        ->where(static function (Builder $query) use ($occurredAtValue): void {
                            $query->whereNull('last_clicked_at')->orWhere('last_clicked_at', '<', $occurredAtValue);
                        })
                        ->update(['last_clicked_at' => $occurredAtValue]);

                    $locked->total_clicks = (int) $locked->total_clicks + 1;

                    if (! $isBot) {
                        $locked->human_clicks = (int) $locked->human_clicks + 1;
                    }

                    if ($counted) {
                        $locked->counted_clicks = (int) $locked->counted_clicks + 1;
                    }

                    if ($locked->first_clicked_at === null || $locked->first_clicked_at->greaterThan($occurredAt)) {
                        $locked->first_clicked_at = $occurredAt;
                    }

                    if ($locked->last_clicked_at === null || $locked->last_clicked_at->lessThan($occurredAt)) {
                        $locked->last_clicked_at = $occurredAt;
                    }
                }

                $recordedLink = $locked;
                $link->setRawAttributes($locked->getAttributes(), true);
            });

            if ($recordedLink instanceof Link) {
                event(new LinkClickRecorded($recordedLink, $click));
            }
        });

        if (! $record) {
            return null;
        }

        event(new LinkClicked($link, $click));

        return $click;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function resolveIpAddress(array $context): ?string
    {
        if (! (bool) config('links.features.tracking.ip.enabled', true)) {
            return null;
        }

        $ip = $this->stringValue($context['ip_address'] ?? null);

        if ($ip === null && app()->bound('request')) {
            $ip = request()->ip();
        }

        if (! is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        return (bool) config('links.features.tracking.ip.anonymize', false)
            ? $this->anonymizeIp($ip)
            : $ip;
    }

    private function anonymizeIp(string $ip): string
    {
        $packed = @inet_pton($ip);

        if ($packed === false) {
            return $ip;
        }

        if (mb_strlen($packed, '8bit') === 4) {
            $packed[3] = "\x00";
        } else {
            for ($i = 6; $i < 16; $i++) {
                $packed[$i] = "\x00";
            }
        }

        $anonymized = inet_ntop($packed);

        return $anonymized === false ? $ip : $anonymized;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function utmValue(array $context, string $key): ?string
    {
        $explicit = $this->stringValue($context[$key] ?? null);

        if ($explicit !== null) {
            return mb_substr($explicit, 0, 255);
        }

        if (! in_array($key, LinkAttributes::UTM_KEYS, true)) {
            return null;
        }

        if (app()->bound('request')) {
            $fromRequest = request()->query($key);

            if (is_string($fromRequest) && $fromRequest !== '') {
                return mb_substr($fromRequest, 0, 255);
            }
        }

        return null;
    }

    private function requestUserAgent(): ?string
    {
        if (! app()->bound('request')) {
            return null;
        }

        return $this->stringValue(request()->userAgent());
    }

    private function requestReferrer(): ?string
    {
        if (! app()->bound('request')) {
            return null;
        }

        return $this->stringValue(request()->headers->get('referer'));
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>|null
     */
    private function propertiesValue(array $context): ?array
    {
        $properties = $context['properties'] ?? null;
        $properties = is_array($properties) ? $properties : [];

        $clickIds = $this->clickIds($context);

        if ($clickIds !== []) {
            $existing = $properties['click_ids'] ?? null;
            $existing = is_array($existing) ? $existing : [];
            $properties['click_ids'] = [...$existing, ...$clickIds];
        }

        $subIds = $this->subIds($context);

        if ($subIds !== []) {
            $existing = $properties['sub_ids'] ?? null;
            $existing = is_array($existing) ? $existing : [];
            $properties['sub_ids'] = [...$existing, ...$subIds];
        }

        return $properties !== [] ? $properties : null;
    }

    /**
     * Dynamic sub IDs from explicit context, then the current request.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, string>
     */
    private function subIds(array $context): array
    {
        $ids = [];

        $map = $context['sub_ids'] ?? null;

        if (is_array($map)) {
            foreach ($map as $key => $value) {
                $value = $this->subIdValue($value);

                if (is_string($key) && in_array($key, ['sub1', 'sub2', 'sub3'], true) && $value !== null) {
                    $ids[$key] = $value;
                }
            }
        }

        foreach (['sub1', 'sub2', 'sub3'] as $key) {
            $explicit = $this->subIdValue($context[$key] ?? null);

            if ($explicit !== null) {
                $ids[$key] = $explicit;

                continue;
            }

            if (isset($ids[$key])) {
                continue;
            }

            if (app()->bound('request')) {
                $fromRequest = request()->query($key);

                if (is_string($fromRequest) && $fromRequest !== '' && mb_strlen($fromRequest) <= 255) {
                    $ids[$key] = $fromRequest;
                }
            }
        }

        return $ids;
    }

    private function subIdValue(mixed $value): ?string
    {
        $value = $this->stringValue($value);

        if ($value === null || mb_strlen($value) > 255) {
            return null;
        }

        return $value;
    }

    /**
     * Ad click IDs from explicit context, then the current request.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, string>
     */
    private function clickIds(array $context): array
    {
        $ids = [];

        $map = $context['click_ids'] ?? null;

        if (is_array($map)) {
            foreach ($map as $key => $value) {
                $value = $this->clickIdValue($value);

                if (is_string($key) && in_array($key, LinkAttributes::CLICK_ID_KEYS, true) && $value !== null) {
                    $ids[$key] = $value;
                }
            }
        }

        foreach (LinkAttributes::CLICK_ID_KEYS as $key) {
            $explicit = $this->clickIdValue($context[$key] ?? null);

            if ($explicit !== null) {
                $ids[$key] = $explicit;

                continue;
            }

            if (isset($ids[$key])) {
                continue;
            }

            if (app()->bound('request')) {
                $fromRequest = request()->query($key);

                if (is_string($fromRequest) && $this->clickIdValue($fromRequest) !== null) {
                    $ids[$key] = $fromRequest;
                }
            }
        }

        return $ids;
    }

    private function boundedString(mixed $value, int $limit): ?string
    {
        $value = $this->stringValue($value);

        return $value === null ? null : mb_substr($value, 0, $limit);
    }

    private function clickIdValue(mixed $value): ?string
    {
        $value = $this->stringValue($value);

        return $value !== null && mb_strlen($value) <= 500 ? $value : null;
    }

    private function nullableIdentity(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    private function sameIdentity(mixed $left, mixed $right): bool
    {
        return $this->nullableIdentity($left) === $this->nullableIdentity($right);
    }

    private function stringValue(mixed $value): ?string
    {
        if (! is_string($value) || mb_trim($value) === '') {
            return null;
        }

        return $value;
    }
}
