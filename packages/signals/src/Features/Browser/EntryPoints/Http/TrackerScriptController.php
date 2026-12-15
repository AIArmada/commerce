<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Browser\EntryPoints\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

final class TrackerScriptController
{
    private const int IMMUTABLE_MAX_AGE_SECONDS = 86400;

    private const int REVALIDATE_MAX_AGE_SECONDS = 3600;

    public static function version(): string
    {
        return self::bundle()['version'];
    }

    public function __invoke(Request $request): Response
    {
        $bundle = self::bundle();
        $etag = $bundle['etag'];
        $requestedVersion = $request->query('v');
        $immutable = is_string($requestedVersion) && hash_equals($bundle['version'], $requestedVersion);
        $cacheControl = $immutable
            ? 'public, max-age=' . self::IMMUTABLE_MAX_AGE_SECONDS . ', immutable'
            : 'public, max-age=' . self::REVALIDATE_MAX_AGE_SECONDS . ', must-revalidate';

        if (self::etagMatches($request->headers->get('If-None-Match'), $etag)) {
            return response('', 304, [
                'Cache-Control' => $cacheControl,
                'ETag' => $etag,
            ]);
        }

        return response($bundle['script'], 200, [
            'Content-Type' => 'application/javascript; charset=UTF-8',
            'Cache-Control' => $cacheControl,
            'ETag' => $etag,
        ]);
    }

    /** @return array{script: string, etag: string, version: string} */
    private static function bundle(): array
    {
        $directory = dirname(__DIR__, 5) . '/resources/js/';
        $trackerScript = (string) config('signals.http.tracker_script', 'tracker.js');
        $pageViewEvent = (string) config('signals.defaults.page_view_event_name', 'page_view');
        $fingerprint = [];

        foreach (['tracker.js', 'transport.js', 'performance.js', 'engagement.js'] as $file) {
            $path = $directory . $file;
            $fingerprint[] = [$file, @filemtime($path), @filesize($path)];
        }

        $cacheKey = 'signals.tracker.bundle.' . hash('sha256', serialize([
            'files' => $fingerprint,
            'tracker_script' => $trackerScript,
            'page_view_event' => $pageViewEvent,
        ]));

        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            $script = $cached['script'] ?? null;
            $etag = $cached['etag'] ?? null;
            $version = $cached['version'] ?? null;

            if (is_string($script) && is_string($etag) && is_string($version)) {
                return ['script' => $script, 'etag' => $etag, 'version' => $version];
            }
        }

        $script = file_get_contents($directory . 'tracker.js');
        $transport = file_get_contents($directory . 'transport.js');
        $performance = file_get_contents($directory . 'performance.js');
        $engagement = file_get_contents($directory . 'engagement.js');

        if ($script === false || $transport === false || $performance === false || $engagement === false) {
            abort(500, 'Signals tracker assets are unavailable.');
        }

        $trackerScriptPattern = preg_quote('/' . mb_ltrim($trackerScript, '/'), '/');

        $script = str_replace('__SIGNALS_TRANSPORT__', str_replace('export function createSignalsTransport', 'function createSignalsTransport', $transport), $script);
        $script = str_replace('__SIGNALS_PERFORMANCE__', str_replace('export function createSignalsPerformance', 'function createSignalsPerformance', $performance), $script);
        $script = str_replace('__SIGNALS_ENGAGEMENT__', str_replace('export function createSignalsEngagement', 'function createSignalsEngagement', $engagement), $script);
        $script = str_replace('__SIGNALS_PAGE_VIEW_EVENT__', json_encode($pageViewEvent, JSON_THROW_ON_ERROR), $script);
        $script = str_replace('__TRACKER_SCRIPT_PATTERN__', $trackerScriptPattern, $script);

        $digest = hash('sha256', $script);
        $bundle = [
            'script' => $script,
            'etag' => '"' . $digest . '"',
            'version' => mb_substr($digest, 0, 16),
        ];

        Cache::put($cacheKey, $bundle, now()->addDay());

        return $bundle;
    }

    private static function etagMatches(?string $header, string $etag): bool
    {
        if ($header === null || $header === '') {
            return false;
        }

        foreach (explode(',', $header) as $candidate) {
            $candidate = mb_trim($candidate);

            if ($candidate === '*') {
                return true;
            }

            if (str_starts_with($candidate, 'W/')) {
                $candidate = mb_substr($candidate, 2);
            }

            if (hash_equals($etag, $candidate)) {
                return true;
            }
        }

        return false;
    }
}
