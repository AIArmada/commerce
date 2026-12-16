<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Support\Catalog;

use AIArmada\Affiliates\Contracts\PromotableProviderInterface;
use InvalidArgumentException;

final class PromotableRegistry
{
    /** @var array<string, PromotableProviderInterface> */
    private array $providers = [];

    public function register(PromotableProviderInterface $provider): void
    {
        $type = $provider->type();

        if ($type === '' || $type !== mb_trim($type) || isset($this->providers[$type])) {
            throw new InvalidArgumentException('Promotable provider types must be unique non-empty strings.');
        }

        $this->providers[$type] = $provider;
    }

    public function hasProviders(): bool
    {
        return $this->providers !== [];
    }

    /**
     * @return array{data: list<array{subject_type: string, subject_key: string, title: string, url: string, amount_minor: int|null, currency: string|null, context: array<string, mixed>}>, next_cursor: string|null, has_more: bool, complete: bool, total: int, revision: string}
     */
    public function page(?string $programId, ?string $cursor, int $limit): array
    {
        $limit = max(1, min(500, $limit));
        $providers = $this->providers;
        ksort($providers, SORT_STRING);

        if ($providers === []) {
            throw new InvalidArgumentException('No promotable providers are registered.');
        }

        $manifest = [];
        $allAttested = true;
        $total = 0;

        foreach ($providers as $type => $provider) {
            $result = $provider->manifest($programId);
            $revision = $result['revision'] ?? null;
            $count = $result['total'] ?? null;
            $attested = is_string($revision) && $revision !== '' && is_int($count) && $count >= 0;

            if (! $attested && ($revision !== null || $count !== null)) {
                throw new InvalidArgumentException("Promotable provider [{$type}] returned an invalid manifest.");
            }

            $manifest[$type] = ['revision' => $revision, 'total' => $count, 'attested' => $attested];
            $allAttested = $allAttested && $attested;
            $total += $attested ? $count : 0;
        }

        $cursorType = null;
        $cursorKey = null;

        if ($cursor !== null && $cursor !== '') {
            $decoded = CatalogCursor::decode($cursor);
            $cursorType = is_string($decoded['t'] ?? null) ? $decoded['t'] : null;
            $cursorKey = is_string($decoded['k'] ?? null) ? $decoded['k'] : null;

            if ($cursorType === null || ! isset($providers[$cursorType]) || $cursorKey === null) {
                throw new InvalidArgumentException('Catalog cursor is invalid.');
            }
        }

        if (! $allAttested) {
            $rows = [];
            $partialTypes = array_keys($providers);

            foreach ($providers as $type => $provider) {
                if (count($rows) >= $limit) {
                    break;
                }

                $page = $this->providerRows($provider, $type, $programId, null, $limit - count($rows));
                array_push($rows, ...$page);
            }

            $pageRows = array_slice($rows, 0, $limit);

            return [
                'data' => $pageRows,
                'next_cursor' => null,
                'has_more' => false,
                'complete' => false,
                'total' => count($pageRows),
                'revision' => hash('sha256', implode('|', ['promotable-partial', (string) $programId, ...$partialTypes])),
            ];
        }

        $rows = [];
        $limitPlusOne = $limit + 1;

        foreach ($providers as $type => $provider) {
            if ($cursorType !== null && strcmp($type, $cursorType) < 0) {
                continue;
            }

            if (count($rows) >= $limitPlusOne) {
                break;
            }

            $afterKey = $cursorType === $type ? $cursorKey : null;
            $page = $this->providerRows($provider, $type, $programId, $afterKey, $limitPlusOne - count($rows));
            array_push($rows, ...$page);
        }

        $hasMore = count($rows) > $limit;
        $pageRows = array_slice($rows, 0, $limit);
        $nextCursor = null;

        if ($hasMore) {
            $last = $pageRows[count($pageRows) - 1];
            $nextCursor = CatalogCursor::encode(['t' => $last['subject_type'], 'k' => $last['subject_key']]);
        }

        $revisionParts = ['promotables', (string) $programId];

        foreach ($manifest as $type => $entry) {
            $revisionParts[] = $type . ':' . (string) $entry['revision'];
        }

        return [
            'data' => $pageRows,
            'next_cursor' => $nextCursor,
            'has_more' => $hasMore,
            'complete' => ! $hasMore,
            'total' => $total,
            'revision' => hash('sha256', implode('|', $revisionParts)),
        ];
    }

    /**
     * @return list<array{subject_type: string, subject_key: string, title: string, url: string, amount_minor: int|null, currency: string|null, context: array<string, mixed>}>
     */
    private function providerRows(PromotableProviderInterface $provider, string $type, ?string $programId, ?string $afterKey, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }

        $raw = $provider->page($programId, $afterKey, $limit);

        if (! array_is_list($raw) || count($raw) > $limit) {
            throw new InvalidArgumentException("Promotable provider [{$type}] returned an invalid page.");
        }

        $rows = [];
        $previousKey = $afterKey;

        foreach ($raw as $row) {
            if (! is_array($row)) {
                throw new InvalidArgumentException("Promotable provider [{$type}] returned a malformed subject.");
            }

            $key = $row['subject_key'] ?? null;

            if ((! is_string($key) && ! is_int($key)) || (string) $key === '' || (string) $key !== mb_trim((string) $key)) {
                throw new InvalidArgumentException("Promotable provider [{$type}] returned an invalid subject key.");
            }

            $key = (string) $key;

            if ($previousKey !== null && strcmp($key, $previousKey) <= 0) {
                throw new InvalidArgumentException("Promotable provider [{$type}] returned subjects out of keyset order.");
            }

            if (! is_string($row['title'] ?? null) || ! is_string($row['url'] ?? null)) {
                throw new InvalidArgumentException("Promotable provider [{$type}] returned an incomplete subject.");
            }

            $amount = $row['amount_minor'] ?? null;

            if ($amount !== null && ! is_int($amount)) {
                throw new InvalidArgumentException("Promotable provider [{$type}] returned an invalid subject amount.");
            }

            $currency = $row['currency'] ?? null;

            if ($currency !== null && ! is_string($currency)) {
                throw new InvalidArgumentException("Promotable provider [{$type}] returned an invalid subject currency.");
            }

            $context = $row['context'] ?? [];

            if (! is_array($context)) {
                throw new InvalidArgumentException("Promotable provider [{$type}] returned invalid subject context.");
            }

            $rows[] = [
                'subject_type' => $type,
                'subject_key' => $key,
                'title' => $row['title'],
                'url' => $row['url'],
                'amount_minor' => $amount,
                'currency' => $currency,
                'context' => $context,
            ];

            $previousKey = $key;
        }

        return $rows;
    }
}
