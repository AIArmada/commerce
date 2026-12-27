<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\Fixtures\FakePageSnapshotRenderer;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Drivers\Http\PinnedHttpClient;
use AIArmada\CommerceSupport\Support\PublicHttpUrlGuard;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapViewport;
use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotRequest;
use AIArmada\Signals\Features\Ingestion\Contracts\RenderedPageSnapshot;
use AIArmada\Signals\Features\Ingestion\Drivers\ChromiumPageSnapshotRenderer;
use AIArmada\Signals\Features\Ingestion\Support\HeatmapPagePolicy;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

uses(SignalsTestCase::class);

function pageSnapshotSecurityRequest(string $origin = 'https://shop.example', string $url = 'https://shop.example/catalog', string $path = '/catalog', int $timeoutSeconds = 10): PageSnapshotRequest
{
    return new PageSnapshotRequest(
        origin: $origin,
        url: $url,
        path: $path,
        pageVersion: 'layout-v1',
        viewport: HeatmapViewport::Desktop,
        viewportWidth: 1440,
        viewportHeight: 900,
        outputPath: mb_rtrim(sys_get_temp_dir(), '/') . '/signals-security-' . bin2hex(random_bytes(8)) . '.png',
        timeoutSeconds: $timeoutSeconds,
        maxBytes: 8388608,
    );
}

function pageSnapshotSecurityRenderer(callable $dns): ChromiumPageSnapshotRenderer
{
    return new ChromiumPageSnapshotRenderer(new PublicHttpUrlGuard($dns), new PinnedHttpClient, new HeatmapPagePolicy);
}

it('rejects private, local, mismatched and query-bearing targets before starting a renderer', function (): void {
    $renderer = pageSnapshotSecurityRenderer(static fn (string $host): array => ['127.0.0.1']);

    expect(fn () => $renderer->render(pageSnapshotSecurityRequest()))->toThrow(RuntimeException::class, 'not a permitted public URL')
        ->and(fn () => $renderer->render(pageSnapshotSecurityRequest('https://shop.example', 'https://shop.example/other', '/catalog')))->toThrow(RuntimeException::class)
        ->and(fn () => $renderer->render(pageSnapshotSecurityRequest('https://shop.example', 'https://shop.example/catalog?token=secret', '/catalog')))->toThrow(RuntimeException::class);

    $public = pageSnapshotSecurityRenderer(static fn (string $host): array => ['93.184.216.34']);
    Http::fake(static fn () => Http::response('<!doctype html><html><body>Login</body></html>', 200, ['Content-Type' => 'text/html']));
    expect(fn () => $public->render(pageSnapshotSecurityRequest('http://shop.example', 'http://shop.example/catalog', '/catalog')))->toThrow(RuntimeException::class, 'missing the approved layout marker');
});

it('rejects redirects, non-html responses, missing markers and version mismatches in preflight', function (): void {
    $renderer = pageSnapshotSecurityRenderer(static fn (string $host): array => ['93.184.216.34']);
    $response = Http::response('', 302, ['Location' => 'https://shop.example/login']);
    Http::fake(static function () use (&$response) {
        return $response;
    });

    expect(fn () => $renderer->render(pageSnapshotSecurityRequest()))->toThrow(RuntimeException::class, 'did not return a public HTML document');

    $response = Http::response('{"ok":true}', 200, ['Content-Type' => 'application/json']);
    expect(fn () => $renderer->render(pageSnapshotSecurityRequest()))->toThrow(RuntimeException::class, 'did not return a public HTML document');

    $response = Http::response('<!doctype html><html><body>Login challenge</body></html>', 200, ['Content-Type' => 'text/html']);
    expect(fn () => $renderer->render(pageSnapshotSecurityRequest()))->toThrow(RuntimeException::class, 'missing the approved layout marker');

    $response = Http::response('<!doctype html><html data-signals-heatmap-version="layout-v2"><body>Wrong layout</body></html>', 200, ['Content-Type' => 'text/html']);
    expect(fn () => $renderer->render(pageSnapshotSecurityRequest()))->toThrow(RuntimeException::class, 'layout version does not match');

    $response = Http::response('<!doctype html><html data-signals-heatmap-version="layout-v1"><body>Approved</body></html>', 200, ['Content-Type' => 'text/html']);
    $request = pageSnapshotSecurityRequest();
    config()->set('signals.integrations.browser.heatmaps.snapshots.node_binary', '/nonexistent/node');

    expect(fn () => $renderer->render($request))->toThrow(RuntimeException::class, 'Page snapshot render failed');

    Http::assertSent(static fn (HttpRequest $request): bool => $request->url() === 'https://shop.example/catalog');
});

it('launches the renderer child with only the configured environment and no inherited sentinel', function (): void {
    $renderer = pageSnapshotSecurityRenderer(static fn (string $host): array => ['93.184.216.34']);
    Http::fake(static fn () => Http::response('<!doctype html><html data-signals-heatmap-version="layout-v1"><body>Approved</body></html>', 200, ['Content-Type' => 'text/html']));

    $directory = sys_get_temp_dir() . '/signals-env-' . bin2hex(random_bytes(8));
    mkdir($directory);
    $capturePath = $directory . '/env.txt';
    $scriptPath = $directory . '/fake-node';
    $variables = [
        'SIGNALS_SNAPSHOT_SENTINEL' => 'worker-secret-value',
        'DB_PASSWORD' => 'worker-db-secret',
    ];
    $originalProcess = array_intersect_key(getenv(), $variables);
    $originalEnv = array_intersect_key($_ENV, $variables);
    $originalServer = array_intersect_key($_SERVER, $variables);

    try {
        file_put_contents($scriptPath, "#!/usr/bin/php\n<?php\nstream_get_contents(STDIN);\nforeach (getenv() as \$name => \$value) { fwrite(STDOUT, \$name . '=' . \$value . \"\\n\"); }\nfile_put_contents('" . $capturePath . "', json_encode(getenv()));\nexit(7);\n");
        chmod($scriptPath, 0755);

        foreach ($variables as $name => $value) {
            putenv($name . '=' . $value);
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }

        config()->set('signals.integrations.browser.heatmaps.snapshots.node_binary', $scriptPath);

        try {
            $renderer->render(pageSnapshotSecurityRequest());
            $this->fail('Expected the fake renderer process to fail.');
        } catch (RuntimeException) {
        }

        $captured = (string) file_get_contents($capturePath);
        $environment = json_decode($captured, true);
        $keys = is_array($environment) ? array_keys($environment) : [];

        expect($captured)->not->toContain('SIGNALS_SNAPSHOT_SENTINEL')
            ->not->toContain('worker-secret-value')
            ->not->toContain('worker-db-secret')
            ->and($environment['LANG'] ?? null)->toBe('C.UTF-8')
            ->and(array_values(array_diff($keys, ['PATH', 'HOME', 'NODE_PATH', 'PLAYWRIGHT_BROWSERS_PATH', 'LANG'])))->toBe([]);
    } finally {
        foreach (array_keys($variables) as $name) {
            putenv(isset($originalProcess[$name]) ? $name . '=' . $originalProcess[$name] : $name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
        $_ENV += $originalEnv;
        $_SERVER += $originalServer;

        @unlink($scriptPath);
        @unlink($capturePath);
        @rmdir($directory);
    }
});

it('fails when preflight consumes the shared renderer deadline', function (): void {
    $renderer = pageSnapshotSecurityRenderer(static fn (string $host): array => ['93.184.216.34']);
    Http::fake(static function () {
        sleep(6);

        return Http::response('<!doctype html><html data-signals-heatmap-version="layout-v1"><body>Approved</body></html>', 200, ['Content-Type' => 'text/html']);
    });

    expect(fn () => $renderer->render(pageSnapshotSecurityRequest(timeoutSeconds: 5)))->toThrow(RuntimeException::class, 'Page snapshot deadline exhausted.');
});

it('validates rendered png bounds and metadata against the contract', function (): void {
    $png = FakePageSnapshotRenderer::png(1440, 900);
    $checksum = hash('sha256', $png);
    $valid = new RenderedPageSnapshot(
        contents: $png,
        width: 1440,
        height: 900,
        documentWidth: 1440,
        documentHeight: 900,
        checksum: $checksum,
        sizeBytes: mb_strlen($png, '8bit'),
        elementBounds: ['hero' => ['x' => 0, 'y' => 0, 'width' => 100, 'height' => 50]],
    );

    expect($valid->checksum)->toBe($checksum)
        ->and(fn () => (new HeatmapPagePolicy)->normalizePath('/catalog/../private'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => (new HeatmapPagePolicy)->normalizePath('/catalog/%2e%2e/private'))->toThrow(InvalidArgumentException::class);
});
