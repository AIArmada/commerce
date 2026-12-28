<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Support;

final class SocialProfileConfig
{
    /**
     * @var list<string>
     */
    private const array RESERVED_SEGMENTS = [
        'p', 'reel', 'reels', 'tv', 'share', 'groups', 'group', 'company', 'watch',
        'shorts', 'playlist', 'results', 'u', 'v', 'i', 'explore', 'stories', 'status',
        'statuses', 'search', 'hashtag', 'home', 'feed', 'events', 'pages', 'people',
        'profile', 'profiles', 'page', 'post', 'posts', 'photo', 'photos', 'album',
        'albums', 'marketplace', 'gaming', 'login', 'signup', 'settings', 'about',
        'privacy', 'help', 'policy', 'terms',
    ];

    public function prefix(string $platform): ?string
    {
        return $this->platformValue($platform, 'prefix');
    }

    public function suffix(string $platform): ?string
    {
        return $this->platformValue($platform, 'suffix');
    }

    public function hasUrlPattern(string $platform): bool
    {
        $config = $this->platformConfig($platform);

        return isset($config['prefix']) || isset($config['suffix']);
    }

    public function buildUrl(string $platform, string $handle): ?string
    {
        $prefix = $this->prefix($platform);
        $suffix = $this->suffix($platform);

        if ($prefix === null && $suffix === null) {
            return null;
        }

        return 'https://' . ($prefix ?? '') . rawurlencode($handle) . ($suffix ?? '');
    }

    /**
     * @return array{prefixHosts: array<string, list<string>>, suffixes: array<string, list<string>>}
     */
    public function platformIndex(): array
    {
        $prefixHosts = [];
        $suffixes = [];
        $platforms = config('contacting.social_profiles.platforms', []);

        if (! is_array($platforms)) {
            return ['prefixHosts' => [], 'suffixes' => []];
        }

        foreach ($platforms as $platform => $config) {
            if (! is_string($platform) || ! is_array($config) || in_array($platform, ['website', 'other'], true)) {
                continue;
            }

            $prefix = is_string($config['prefix'] ?? null) ? $config['prefix'] : null;
            $suffix = is_string($config['suffix'] ?? null) ? $config['suffix'] : null;

            if ($prefix !== null) {
                $host = parse_url('https://' . $prefix, PHP_URL_HOST);

                if (is_string($host) && $host !== '') {
                    $prefixHosts[$this->normalizeHost($host)][] = $platform;
                }
            }

            if ($suffix !== null) {
                $clean = mb_strtolower(mb_ltrim($suffix, '.'));

                if ($clean !== '') {
                    $suffixes['.' . $clean][] = $platform;
                }
            }
        }

        return ['prefixHosts' => $prefixHosts, 'suffixes' => $suffixes];
    }

    public function extractHandle(string $platform, string $url): ?string
    {
        $url = explode('?', $url)[0];
        $url = explode('#', $url)[0];

        $prefix = $this->prefix($platform);
        $suffix = $this->suffix($platform);

        if ($prefix !== null) {
            $handle = $this->extractFromPrefix($prefix, $url);

            if ($handle !== null) {
                return $handle;
            }
        }

        if ($suffix !== null) {
            $handle = $this->extractFromSuffix($suffix, $url);

            if ($handle !== null) {
                return $handle;
            }
        }

        return null;
    }

    private function extractFromPrefix(string $prefix, string $url): ?string
    {
        $parsedUrl = parse_url($url);
        $parsedPrefix = parse_url('https://' . $prefix);

        if (! is_array($parsedUrl) || ! isset($parsedUrl['host']) || ! is_array($parsedPrefix) || ! isset($parsedPrefix['host'])) {
            return null;
        }

        if ($this->normalizeHost((string) $parsedUrl['host']) !== $this->normalizeHost((string) $parsedPrefix['host'])) {
            return null;
        }

        $prefixPath = (string) ($parsedPrefix['path'] ?? '');
        $urlPath = (string) ($parsedUrl['path'] ?? '');
        $prefixPathLower = mb_strtolower($prefixPath);
        $urlPathLower = mb_strtolower($urlPath);

        if ($prefixPath === '' || $prefixPath === '/') {
            $candidatePath = mb_ltrim($urlPath, '/');
        } elseif (str_starts_with($urlPathLower, $prefixPathLower)) {
            $candidatePath = mb_ltrim(mb_substr($urlPath, mb_strlen($prefixPath)), '/');
        } elseif (str_ends_with($prefixPathLower, '@')) {
            $candidatePath = mb_ltrim($urlPath, '/');
        } else {
            return null;
        }

        if ($candidatePath === '') {
            return null;
        }

        $segments = explode('/', $candidatePath);
        $handle = mb_ltrim($segments[0], '@');

        return $this->isValidHandle($handle) ? $handle : null;
    }

    private function extractFromSuffix(string $suffix, string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return null;
        }

        $host = mb_strtolower($host);
        $suffixClean = mb_strtolower(mb_ltrim($suffix, '.'));
        $dotSuffix = '.' . $suffixClean;

        if (! str_ends_with($host, $dotSuffix)) {
            return null;
        }

        $subdomain = mb_substr($host, 0, -mb_strlen($dotSuffix));

        if ($subdomain === '' || in_array($subdomain, ['www', 'm', 'mobile'], true) || str_contains($subdomain, '.')) {
            return null;
        }

        return preg_match('/^[A-Za-z0-9_-]+$/', $subdomain) === 1 ? $subdomain : null;
    }

    private function normalizeHost(string $host): string
    {
        $host = mb_strtolower($host);

        return (string) preg_replace('/^www\./', '', $host);
    }

    private function isValidHandle(string $handle): bool
    {
        if ($handle === '' || mb_strlen($handle) > 64) {
            return false;
        }

        if (preg_match('/^[A-Za-z0-9._~-]+$/', $handle) !== 1) {
            return false;
        }

        return ! in_array(mb_strtolower($handle), self::RESERVED_SEGMENTS, true);
    }

    private function platformValue(string $platform, string $key): ?string
    {
        $config = $this->platformConfig($platform);

        if (is_array($config) && isset($config[$key]) && is_string($config[$key])) {
            return $config[$key];
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function platformConfig(string $platform): ?array
    {
        $config = config('contacting.social_profiles.platforms.' . $platform);

        return is_array($config) ? $config : null;
    }
}
