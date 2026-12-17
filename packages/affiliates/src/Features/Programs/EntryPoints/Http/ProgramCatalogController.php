<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\EntryPoints\Http;

use AIArmada\Affiliates\Features\Programs\Api\MerchantCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class ProgramCatalogController extends Controller
{
    public function __construct(private readonly MerchantCatalog $catalog) {}

    public function index(): JsonResponse
    {
        if (! (bool) config('affiliates.catalog.enabled', true)) {
            return response()->json(['message' => 'Catalog disabled'], 404);
        }

        try {
            $cursor = $this->cursor();
            $limit = $this->limit(100);

            return response()->json($this->catalog->availableProgramsPage($cursor, $limit));
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function show(string $id): JsonResponse
    {
        if (! (bool) config('affiliates.catalog.enabled', true)) {
            return response()->json(['message' => 'Catalog disabled'], 404);
        }

        $snapshot = Str::isUuid($id) ? $this->catalog->snapshotById($id) : null;

        if ($snapshot === null) {
            return response()->json(['message' => 'Program not found'], 404);
        }

        $request = request();

        if (! $request->query->has('cursor') && ! $request->query->has('limit')) {
            return response()->json($snapshot->payload);
        }

        try {
            $page = $this->catalog->subjectsPage($id, $this->cursor(), $this->limit(max(1, (int) config('affiliates.catalog.max_subjects', 500))));
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $payload = $snapshot->payload;
        $payload['subjects'] = $page['data'];
        $payload['next_cursor'] = $page['next_cursor'];
        $payload['has_more'] = $page['has_more'];
        $payload['complete'] = $page['complete'];
        $payload['subjects_complete'] = $page['complete'];
        $payload['subjects_total'] = $page['total'];
        $payload['revision'] = $page['revision'];
        $payload['truncated'] = ! $page['complete'] && $page['next_cursor'] === null && ! $page['has_more'];

        return response()->json($payload);
    }

    private function cursor(): ?string
    {
        $value = request()->query('cursor');

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException('Catalog cursor is invalid.');
        }

        return $value;
    }

    private function limit(int $default): int
    {
        $value = request()->query('limit');

        if ($value === null || $value === '') {
            return max(1, min(500, $default));
        }

        if (! is_string($value) || ! ctype_digit($value)) {
            throw new InvalidArgumentException('Catalog limit is invalid.');
        }

        return max(1, min(500, (int) $value));
    }
}
