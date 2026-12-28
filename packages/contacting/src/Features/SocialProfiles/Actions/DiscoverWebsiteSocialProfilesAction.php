<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Features\SocialProfiles\Actions;

use AIArmada\CommerceSupport\Support\AbsoluteHttpUrl;
use AIArmada\Contacting\Contracts\PublicHtmlFetcher;
use AIArmada\Contacting\Support\SocialProfileConfig;
use DOMDocument;
use Lorisleiva\Actions\Concerns\AsAction;
use Throwable;

class DiscoverWebsiteSocialProfilesAction
{
    use AsAction;

    public function __construct(
        private readonly SocialProfileConfig $socialProfileConfig,
        private readonly PublicHtmlFetcher $htmlFetcher,
    ) {}

    /**
     * @return list<array{platform: string, handle: string, url: string, is_public: bool, is_primary: bool}>
     */
    public function handle(?string $websiteUrl): array
    {
        $websiteUrl = AbsoluteHttpUrl::normalize($websiteUrl);

        if ($websiteUrl === null) {
            return [];
        }

        $directProfiles = $this->extractSocialProfilesFromUrls([$websiteUrl]);

        if ($directProfiles !== []) {
            return $directProfiles;
        }

        try {
            $html = $this->htmlFetcher->fetch($websiteUrl);
        } catch (Throwable) {
            return [];
        }

        return $html === null
            ? []
            : array_merge($directProfiles, $this->extractSocialProfiles($html));
    }

    /**
     * @param  list<string>  $urls
     * @return list<array{platform: string, handle: string, url: string, is_public: bool, is_primary: bool}>
     */
    public function extractSocialProfilesFromUrls(array $urls): array
    {
        $profiles = [];
        $index = $this->socialProfileConfig->platformIndex();

        foreach ($urls as $url) {
            if (! $this->isAbsoluteHttpUrl($url)) {
                continue;
            }

            $profile = $this->extractProfileFromUrl($url, $index);

            if ($profile !== null) {
                $profiles[] = $profile;
            }
        }

        return $this->uniqueProfiles($profiles);
    }

    /**
     * @return list<array{platform: string, handle: string, url: string, is_public: bool, is_primary: bool}>
     */
    public function extractSocialProfiles(string $html): array
    {
        $document = new DOMDocument;
        $previousErrors = libxml_use_internal_errors(true);

        try {
            $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
        }

        $profiles = [];
        $seen = [];
        $index = $this->socialProfileConfig->platformIndex();

        foreach ($document->getElementsByTagName('a') as $anchor) {
            $url = mb_trim($anchor->getAttribute('href'));

            if (! $this->isAbsoluteHttpUrl($url)) {
                continue;
            }

            $profile = $this->extractProfileFromUrl($url, $index);

            if ($profile === null) {
                continue;
            }

            $key = $profile['platform'] . '|' . $profile['handle'];

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $profiles[] = $profile;

            if (count($profiles) >= 30) {
                break;
            }
        }

        return $this->uniqueProfiles($profiles);
    }

    /**
     * @param  array{prefixHosts: array<string, list<string>>, suffixes: array<string, list<string>>}  $index
     * @return array{platform: string, handle: string, url: string, is_public: bool, is_primary: bool}|null
     */
    private function extractProfileFromUrl(string $url, array $index): ?array
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return null;
        }

        $host = mb_strtolower($host);
        $host = (string) preg_replace('/^www\./', '', $host);
        $candidates = $index['prefixHosts'][$host] ?? [];

        foreach ($index['suffixes'] as $suffix => $platforms) {
            if (str_ends_with($host, $suffix)) {
                $candidates = [...$candidates, ...$platforms];
            }
        }

        foreach (array_values(array_unique($candidates)) as $platform) {
            $handle = $this->socialProfileConfig->extractHandle($platform, $url);

            if (! is_string($handle) || $handle === '') {
                continue;
            }

            return [
                'platform' => $platform,
                'handle' => $handle,
                'url' => $url,
                'is_public' => true,
                'is_primary' => false,
            ];
        }

        return null;
    }

    /**
     * @param  list<array{platform: string, handle: string, url: string, is_public: bool, is_primary: bool}>  $profiles
     * @return list<array{platform: string, handle: string, url: string, is_public: bool, is_primary: bool}>
     */
    private function uniqueProfiles(array $profiles): array
    {
        return array_values(collect($profiles)
            ->unique(static fn (array $profile): string => $profile['platform'] . '|' . $profile['handle'])
            ->all());
    }

    private function isAbsoluteHttpUrl(string $url): bool
    {
        return AbsoluteHttpUrl::normalize($url) !== null;
    }
}
