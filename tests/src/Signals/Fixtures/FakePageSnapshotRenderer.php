<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Signals\Fixtures;

use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotRenderer;
use AIArmada\Signals\Features\Ingestion\Contracts\PageSnapshotRequest;
use AIArmada\Signals\Features\Ingestion\Contracts\RenderedPageSnapshot;
use Closure;
use RuntimeException;

final class FakePageSnapshotRenderer implements PageSnapshotRenderer
{
    public int $calls = 0;

    /** @var list<PageSnapshotRequest> */
    public array $requests = [];

    public function __construct(private readonly ?Closure $callback = null) {}

    public function render(PageSnapshotRequest $request): RenderedPageSnapshot
    {
        $this->calls++;
        $this->requests[] = $request;

        if ($this->callback !== null) {
            $result = ($this->callback)($request);

            if (! $result instanceof RenderedPageSnapshot) {
                throw new RuntimeException('Test renderer callback must return RenderedPageSnapshot.');
            }

            return $result;
        }

        $contents = self::png($request->viewportWidth, $request->viewportHeight);

        return new RenderedPageSnapshot(
            contents: $contents,
            width: $request->viewportWidth,
            height: $request->viewportHeight,
            documentWidth: $request->viewportWidth,
            documentHeight: $request->viewportHeight,
            checksum: hash('sha256', $contents),
            sizeBytes: mb_strlen($contents, '8bit'),
            elementBounds: ['hero' => ['x' => 10, 'y' => 20, 'width' => 100, 'height' => 50]],
        );
    }

    public static function png(int $width, int $height): string
    {
        return "\x89PNG\r\n\x1a\n"
            . pack('N', 13)
            . 'IHDR'
            . pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0)
            . "\x00\x00\x00\x00IEND\xaeB\x60\x82";
    }
}
