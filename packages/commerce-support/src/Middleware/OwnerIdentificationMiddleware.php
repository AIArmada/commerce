<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Middleware;

use AIArmada\CommerceSupport\Support\OwnerContext;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;

abstract class OwnerIdentificationMiddleware
{
    /**
     * Handle the incoming request.
     *
     * @param  Closure(Request): (Response|RedirectResponse)  $next
     * @return Response|RedirectResponse
     */
    public function handle(Request $request, Closure $next)
    {
        $owner = $this->resolveOwnerFromRequest($request);

        OwnerContext::setForRequest($owner);

        try {
            return $next($request);
        } finally {
        }
    }

    /**
     * Resolve the owner from the incoming request.
     *
     * Implement this method to extract owner identification from domain, header,
     * auth context, or other request data.
     *
     * Return `null` for global/unauthenticated/multi-tenant contexts.
     *
     *
     * @throws RuntimeException if owner mode is enabled but owner cannot be resolved
     *                          and the route requires explicit owner context
     */
    abstract protected function resolveOwnerFromRequest(Request $request): ?Model;
}
