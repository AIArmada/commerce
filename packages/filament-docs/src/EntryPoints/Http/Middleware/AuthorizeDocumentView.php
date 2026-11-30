<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\EntryPoints\Http\Middleware;

use AIArmada\CommerceSupport\Events\OwnerNotResolvedForRequestEvent;
use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerRouteBinding;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Docs\Models\Doc;
use AIArmada\FilamentDocs\Support\DocPermissions;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class AuthorizeDocumentView
{
    public function handle(Request $request, Closure $next): Response
    {
        $value = $request->route('doc');

        if ($value instanceof Doc) {
            $doc = $value;
        } elseif (is_string($value) && $value !== '') {
            $doc = $this->resolveDocument($request, $value);
        } else {
            throw new NotFoundHttpException('Document not found.');
        }

        $request->route()?->setParameter('doc', $doc);

        $user = $request->user();

        abort_unless($user !== null, 403);

        $gate = Gate::forUser($user);

        if ($gate->getPolicyFor($doc) !== null) {
            abort_unless($gate->allows('view', $doc), 403);
        } else {
            abort_unless(DocPermissions::allows(DocPermissions::DOCUMENT, 'view'), 403);
        }

        return $next($request);
    }

    private function resolveDocument(Request $request, string $value): Doc
    {
        if (! OwnerScopeConfigFactory::fromConfig('docs.owner')->enabled) {
            $doc = Doc::query()->find($value);

            if (! $doc instanceof Doc) {
                throw new NotFoundHttpException('Document not found.');
            }

            return $doc;
        }

        if (OwnerContext::resolve() === null && ! OwnerContext::isExplicitGlobal()) {
            event(new OwnerNotResolvedForRequestEvent($request));

            throw NoCurrentOwnerException::forRequest($request);
        }

        try {
            $doc = OwnerRouteBinding::resolve(
                modelClass: Doc::class,
                value: $value,
                includeGlobal: OwnerScopeConfigFactory::fromConfig('docs.owner')->includeGlobal,
            );
        } catch (AuthorizationException) {
            throw new NotFoundHttpException('Document not found.');
        }

        if (! $doc instanceof Doc) {
            throw new NotFoundHttpException('Document not found.');
        }

        return $doc;
    }
}
