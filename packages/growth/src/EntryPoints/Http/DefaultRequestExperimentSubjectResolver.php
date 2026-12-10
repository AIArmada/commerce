<?php

declare(strict_types=1);

namespace AIArmada\Growth\EntryPoints\Http;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Growth\Models\Experiment;
use AIArmada\Growth\Queries\ScopeSignalQueryToOwner;
use AIArmada\Signals\Data\SignalsBrowserContext;
use AIArmada\Signals\Features\Ingestion\Api\IngestionApi;
use AIArmada\Signals\Support\Http\SignalsBrowserContextManager;
use AIArmada\Signals\Support\SignalIdentifier;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Throwable;

final class DefaultRequestExperimentSubjectResolver implements RequestExperimentSubjectResolver
{
    public function __construct(
        private readonly ScopeSignalQueryToOwner $scopeSignalQueryToOwner,
        private readonly SignalsBrowserContextManager $browserContextManager,
        private readonly IngestionApi $ingestionApi,
    ) {}

    public function resolve(Request $request, Experiment $experiment): RequestExperimentSubjects
    {
        $owner = OwnerContext::fromTypeAndId($experiment->owner_type, $experiment->owner_id);
        $browserContext = $this->browserContextManager->current($request);

        return new RequestExperimentSubjects(
            identity: $this->resolveIdentity($request, $experiment, $owner),
            session: $this->resolveSession($request, $experiment, $owner, $browserContext),
            anonymousId: $this->resolveAnonymousId($request, $browserContext),
        );
    }

    private function resolveIdentity(Request $request, Experiment $experiment, ?Model $owner): ?Model
    {
        $user = $this->resolveUser($request);

        if (! $user instanceof Model) {
            return null;
        }

        $userIdentifier = $this->stringValue($user->getAuthIdentifier());

        if ($userIdentifier === null) {
            return null;
        }

        $identity = $this->identityQuery($experiment, $owner)
            ->where('auth_user_type', $user->getMorphClass())
            ->where('auth_user_id', $userIdentifier)
            ->first();

        return $identity instanceof Model ? $identity : null;
    }

    private function resolveSession(
        Request $request,
        Experiment $experiment,
        ?Model $owner,
        ?SignalsBrowserContext $browserContext,
    ): ?Model {
        $sessionIdentifier = $this->resolveSessionIdentifier($request, $browserContext);

        if ($sessionIdentifier === null) {
            return null;
        }

        /** @var class-string<Model> $signalSessionModelClass */
        $signalSessionModelClass = $this->ingestionApi->signalSessionModelClass();
        $session = $this->scopeSignalQueryToOwner
            ->handle(
                $signalSessionModelClass::query()
                    ->where('tracked_property_id', $experiment->tracked_property_id),
                $owner,
            )
            ->where('session_identifier', $sessionIdentifier)
            ->first();

        return $session instanceof Model ? $session : null;
    }

    private function resolveAnonymousId(Request $request, ?SignalsBrowserContext $browserContext): ?string
    {
        if ($browserContext instanceof SignalsBrowserContext) {
            return $browserContext->visitorId;
        }

        $source = $this->resolveAnonymousIdSource();
        $key = $this->resolveAnonymousIdKey();

        return match ($source) {
            'header' => $this->stringValue($request->headers->get($key)),
            default => $this->stringValue($request->cookie($key)),
        };
    }

    private function resolveSessionIdentifier(Request $request, ?SignalsBrowserContext $browserContext): ?string
    {
        if ($browserContext instanceof SignalsBrowserContext) {
            return $browserContext->sessionId;
        }

        $source = $this->resolveSessionIdentifierSource();
        $key = $source === 'laravel' ? null : $this->resolveSessionIdentifierKey();

        return match ($source) {
            'cookie' => $this->stringValue($request->cookie($key ?? '')),
            'header' => $this->stringValue($request->headers->get($key ?? '')),
            default => $this->resolveLaravelSessionIdentifier($request),
        };
    }

    /**
     * @return Builder<Model>
     */
    private function identityQuery(Experiment $experiment, ?Model $owner): Builder
    {
        /** @var class-string<Model> $signalIdentityModelClass */
        $signalIdentityModelClass = $this->ingestionApi->signalIdentityModelClass();

        return $this->scopeSignalQueryToOwner->handle(
            $signalIdentityModelClass::query()
                ->where('tracked_property_id', $experiment->tracked_property_id),
            $owner,
        );
    }

    private function resolveUser(Request $request): ?Authenticatable
    {
        $user = $request->user();

        return $user instanceof Authenticatable ? $user : null;
    }

    private function resolveLaravelSessionIdentifier(Request $request): ?string
    {
        if (! $request->hasSession()) {
            return null;
        }

        try {
            return $this->stringValue($request->session()->getId());
        } catch (Throwable) {
            return null;
        }
    }

    private function stringValue(mixed $value): ?string
    {
        return SignalIdentifier::normalize($value);
    }

    private function resolveAnonymousIdSource(): string
    {
        $source = mb_strtolower(mb_trim((string) config('growth.http.experiment_middleware.anonymous_id_source', 'cookie')));

        if (! in_array($source, ['cookie', 'header'], true)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid growth http.experiment_middleware.anonymous_id_source [%s]. Supported values: cookie, header.',
                $source,
            ));
        }

        return $source;
    }

    private function resolveSessionIdentifierSource(): string
    {
        $source = mb_strtolower(mb_trim((string) config('growth.http.experiment_middleware.session_identifier_source', 'cookie')));

        if (! in_array($source, ['laravel', 'cookie', 'header'], true)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid growth http.experiment_middleware.session_identifier_source [%s]. Supported values: laravel, cookie, header.',
                $source,
            ));
        }

        return $source;
    }

    private function resolveAnonymousIdKey(): string
    {
        $key = mb_trim((string) config(
            'growth.http.experiment_middleware.anonymous_id_key',
            (string) config('signals.integrations.browser.identifiers.visitor_cookie_name', 'sig_vid'),
        ));

        if ($key === '') {
            throw new InvalidArgumentException(
                'Invalid growth http.experiment_middleware.anonymous_id_key. Value cannot be empty.',
            );
        }

        return $key;
    }

    private function resolveSessionIdentifierKey(): string
    {
        $key = mb_trim((string) config(
            'growth.http.experiment_middleware.session_identifier_key',
            (string) config('signals.integrations.browser.identifiers.session_cookie_name', 'sig_sid'),
        ));

        if ($key === '') {
            throw new InvalidArgumentException(
                'Invalid growth http.experiment_middleware.session_identifier_key. Value cannot be empty.',
            );
        }

        return $key;
    }
}
