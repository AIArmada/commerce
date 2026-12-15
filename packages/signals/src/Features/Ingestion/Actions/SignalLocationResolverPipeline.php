<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\Signals\Contracts\ReverseGeocoderContract;
use AIArmada\Signals\Contracts\SignalLocationResolverContract;
use AIArmada\Signals\Data\SessionLocation;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\ReadSignalConsent;
use AIArmada\Signals\Features\Ingestion\Support\ConsentProof;
use AIArmada\Signals\Features\Ingestion\Support\LockedSignalContext;
use AIArmada\Signals\Features\Ingestion\Support\SignalOwnershipGuard;
use Carbon\CarbonImmutable;

final class SignalLocationResolverPipeline
{
    /** @var ReverseGeocoderContract[] */
    private array $geocoders = [];

    /** @var SignalLocationResolverContract[] */
    private array $resolvers = [];

    public function registerGeocoder(ReverseGeocoderContract $geocoder): void
    {
        if (! in_array($geocoder, $this->geocoders, true)) {
            $this->geocoders[] = $geocoder;
        }
    }

    public function registerResolver(SignalLocationResolverContract $resolver): void
    {
        if (! in_array($resolver, $this->resolvers, true)) {
            $this->resolvers[] = $resolver;
        }
    }

    public function run(SignalSession $session): void
    {
        if (! config('signals.features.geolocation.enabled', false)
            || ! config('signals.features.geolocation.reverse_geocode.enabled', false)
            || $session->consent_id === null) {
            return;
        }

        $consentId = $session->consent_id;
        $propertyId = $session->tracked_property_id;
        $sessionId = (string) $session->getKey();
        $connectionName = $session->getConnectionName();

        $geocoderResult = null;
        $authorized = null;

        foreach ($this->geocoders as $geocoder) {
            $authorized = $this->authorizeDispatch($session, $propertyId, $consentId, $sessionId);

            if ($authorized === null) {
                return;
            }

            $geocoded = $geocoder->reverseGeocode($authorized['latitude'], $authorized['longitude']);

            if ($geocoded !== null) {
                $geocoderResult = [$geocoded, $geocoder->getProviderName()];

                break;
            }
        }

        if ($geocoderResult === null) {
            return;
        }

        [$result, $providerName] = $geocoderResult;
        $property = $authorized['property'];
        $consentRevision = $authorized['consentRevision'];
        $latitude = $authorized['latitude'];
        $longitude = $authorized['longitude'];
        $geolocationCapturedAt = $authorized['geolocationCapturedAt'];

        $session->getConnection()->transaction(function () use ($connectionName, $property, $sessionId, $consentId, $consentRevision, $latitude, $longitude, $geolocationCapturedAt, $result, $providerName): void {
            try {
                LockedSignalContext::run(
                    app(ReadSignalConsent::class),
                    $property,
                    [],
                    new ConsentProof($consentId, $consentRevision),
                    function (LockedSignalContext $context) use ($connectionName, $sessionId, $consentId, $consentRevision, $latitude, $longitude, $geolocationCapturedAt, $result, $providerName): void {
                        $lockedProperty = $context->property();
                        $grant = $context->grantFor($lockedProperty);

                        if (! $grant->allows('precise_location', CarbonImmutable::now())) {
                            return;
                        }

                        $locked = SignalSession::on($connectionName)->forOwner()->whereKey($sessionId)->lockForUpdate()->first();
                        $grantRevision = $grant->revision();

                        if ($locked === null || $locked->reverse_geocoded_at !== null
                            || $locked->consent_id !== $consentId
                            || $grantRevision === null || ! hash_equals($grantRevision, $consentRevision)
                            || $locked->geolocation_captured_at === null
                            || ! $locked->geolocation_captured_at->equalTo($geolocationCapturedAt)
                            || $locked->geolocation_captured_at->lessThan($grant->decided_at)
                            || $locked->latitude === null || $locked->longitude === null
                            || abs((float) $locked->latitude - $latitude) >= 1e-7
                            || abs((float) $locked->longitude - $longitude) >= 1e-7) {
                            return;
                        }

                        SignalOwnershipGuard::withVerifiedContext($context, function () use ($locked, $result, $providerName): void {
                            $locked->update([
                                'resolved_country_code' => $result->countryCode,
                                'resolved_country_name' => $result->countryName,
                                'resolved_state' => $result->state,
                                'resolved_city' => $result->city,
                                'resolved_postcode' => $result->postcode,
                                'resolved_formatted_address' => $result->formattedAddress,
                                'reverse_geocode_provider' => $providerName,
                                'reverse_geocoded_at' => CarbonImmutable::now(),
                            ]);
                        });

                        $location = new SessionLocation(
                            sessionId: (string) $locked->getKey(),
                            trackedPropertyId: (string) $locked->tracked_property_id,
                            ownerType: $locked->owner_type,
                            ownerId: $locked->owner_id,
                            latitude: (float) $locked->latitude,
                            longitude: (float) $locked->longitude,
                            provider: $providerName,
                            result: $result,
                        );

                        foreach ($this->resolvers as $resolver) {
                            $resolver->resolve($location);
                        }
                    },
                );
            } catch (SignalConsentDenied) {
                return;
            }
        });
    }

    /**
     * @return array{property: TrackedProperty, consentRevision: string, latitude: float, longitude: float, geolocationCapturedAt: CarbonImmutable}|null
     */
    private function authorizeDispatch(SignalSession $session, string $propertyId, string $consentId, string $sessionId): ?array
    {
        $connectionName = $session->getConnectionName();

        return $session->getConnection()->transaction(function () use ($connectionName, $propertyId, $consentId, $sessionId): ?array {
            $lockedProperty = TrackedProperty::on($connectionName)->forOwner()->whereKey($propertyId)->where('is_active', true)->sharedLock()->first();

            if ($lockedProperty === null) {
                return null;
            }

            $grant = SignalConsent::on($connectionName)->forOwner()->where('tracked_property_id', $propertyId)->whereKey($consentId)->sharedLock()->first();

            if ($grant === null || ! $grant->allows('precise_location', CarbonImmutable::now())) {
                return null;
            }

            $revision = $grant->revision();

            if ($revision === null) {
                return null;
            }

            $locked = SignalSession::on($connectionName)->forOwner()->whereKey($sessionId)->sharedLock()->first();

            if ($locked === null || $locked->consent_id !== $consentId
                || $locked->reverse_geocoded_at !== null
                || $locked->latitude === null || $locked->longitude === null
                || $locked->geolocation_captured_at === null
                || $locked->geolocation_captured_at->lessThan($grant->decided_at)) {
                return null;
            }

            return [
                'property' => $lockedProperty,
                'consentRevision' => $revision,
                'latitude' => (float) $locked->latitude,
                'longitude' => (float) $locked->longitude,
                'geolocationCapturedAt' => $locked->geolocation_captured_at,
            ];
        });
    }
}
