<?php

declare(strict_types=1);

namespace AIArmada\Links\Actions;

use AIArmada\Links\Models\Link;
use AIArmada\Links\Models\LinkClick;
use Illuminate\Support\Str;
use LogicException;

final readonly class ReadHumanClickCount
{
    public function handle(string $publicLinkId, string $subjectType, string $subjectId, string $clickId): ?int
    {
        if (! Str::isUuid($publicLinkId) || ! Str::isUuid($subjectId) || ! Str::isUuid($clickId) || $subjectType === '') {
            return null;
        }

        if ((new Link)->getConnection() !== (new LinkClick)->getConnection()) {
            throw new LogicException('Click projection requires a shared Links connection.');
        }

        $link = Link::query()->withoutOwnerScope()->whereKey($publicLinkId)
            ->where('subject_type', $subjectType)->where('subject_id', $subjectId)->first();

        if ($link === null || ! LinkClick::query()->withoutOwnerScope()->whereKey($clickId)
            ->where('link_id', $publicLinkId)->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)->where('is_bot', false)->exists()) {
            return null;
        }

        return $link->human_clicks;
    }
}
