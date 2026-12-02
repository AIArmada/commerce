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
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class AuthorizeDocumentView
{
    public function handle(Request $request, Closure $next): Response
    {
        $value = $request->route('doc');

        if ($value instanceof Doc) {
            $value = $value->exists ? $value->getKey() : null;
        }

        if (! is_string($value) || ! Str::isUuid($value)) {
            throw new NotFoundHttpException('Document not found.');
        }

        $doc = $this->resolveDocument($request, $value);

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
        $config = OwnerScopeConfigFactory::forModelClass(Doc::class);

        if (! $config->enabled) {
            $doc = Doc::query()->find($value);

            if (! $doc instanceof Doc) {
                throw new NotFoundHttpException('Document not found.');
            }

            return $doc;
        }

        if (OwnerContext::resolveConfigured($config) === null && ! OwnerContext::isExplicitGlobal()) {
            event(new OwnerNotResolvedForRequestEvent($request));

            throw NoCurrentOwnerException::forRequest($request);
        }

        try {
            $doc = OwnerRouteBinding::resolve(
                modelClass: Doc::class,
                value: $value,
                includeGlobal: $config->includeGlobal,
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
