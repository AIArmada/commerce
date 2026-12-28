<?php

declare(strict_types=1);

namespace AIArmada\Links\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Links\Contracts\LinkGateInterface;
use AIArmada\Links\Data\LinkGateContext;
use AIArmada\Links\Models\Link;
use AIArmada\Links\Support\LinkOwnerResolution;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

final class ResolveLink
{
    use AsAction;

    public function handle(string $slug): ?Link
    {
        $link = $this->findBySlug($slug);

        if (! $link instanceof Link) {
            return null;
        }

        if ($this->blockedReasonFor($link) !== null) {
            return null;
        }

        return $link;
    }

    /**
     * Why a slug does not resolve. Null when the slug is missing or resolves fine.
     *
     * Core reasons are 'deactivated', 'expired' and 'limit_reached'; anything
     * else comes from the bound link gate.
     */
    public function blockedReason(string $slug): ?string
    {
        $link = $this->findBySlug($slug);

        if (! $link instanceof Link) {
            return null;
        }

        return $this->blockedReasonFor($link);
    }

    public function resolveOwner(Link $link): LinkOwnerResolution
    {
        try {
            return new LinkOwnerResolution(true, OwnerContext::fromTypeAndIdOrFail($link->owner_type, $link->owner_id));
        } catch (ModelNotFoundException | InvalidArgumentException) {
            return new LinkOwnerResolution(false, null);
        }
    }

    public function blockedReasonFor(Link $link, ?LinkOwnerResolution $ownerResolution = null): ?string
    {
        $resolution = $ownerResolution ?? $this->resolveOwner($link);

        if (! $resolution->valid) {
            return 'owner_unknown';
        }

        $owner = $resolution->owner;

        if ($link->deactivated_at !== null) {
            return 'deactivated';
        }

        if ($link->isExpired()) {
            return 'expired';
        }

        if ($link->hasReachedClickLimit()) {
            return 'limit_reached';
        }

        return OwnerContext::withOwner($owner, fn (): ?string => app(LinkGateInterface::class)->blockedReason(new LinkGateContext((string) $link->getKey(), $link->slug, $link->subject_type, $link->subject_id)));
    }

    public function findUnbrandedPublicSubject(string $slug, string $subjectType): ?Link
    {
        if (! OwnerContext::isExplicitGlobal()) {
            throw new AuthorizationException('Public subject resolution requires explicit global context.');
        }

        if ($slug === '' || $subjectType === '') {
            return null;
        }

        return Link::query()->withoutOwnerScope()
            ->where('slug', $slug)
            ->whereNull('slug_prefix')
            ->where('subject_type', $subjectType)
            ->where('require_signature', false)
            ->first();
    }

    private function findBySlug(string $slug): ?Link
    {
        $slug = mb_trim($slug);

        if ($slug === '') {
            return null;
        }

        return Link::query()->withoutOwnerScope()->where('slug', $slug)->first();
    }
}
