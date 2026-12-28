<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Exceptions\AffiliateNotFoundException;
use AIArmada\Affiliates\Features\Attribution\Data\TrackingLinkSubjectData;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Support\AffiliateLinkDestination;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationReader;
use AIArmada\Affiliates\Features\Programs\Api\TrackingProgramGuard;
use AIArmada\Links\Actions\CreatePublicLink;
use AIArmada\Links\Actions\GenerateLinkUrl;
use AIArmada\Links\LinksServiceProvider;
use AIArmada\Links\Models\Link;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final readonly class CreateTrackingLink
{
    public function __construct(private TrackingProgramGuard $programs) {}

    /** @param array<string, mixed> $attributes */
    public function handle(string $affiliateId, string $destinationUrl, array $attributes = [], ?string $verifiedHost = null, ?string $externalParameter = null, ?string $grantId = null): AffiliateLink
    {
        $programId = Arr::get($attributes, 'program_id');

        if ($grantId !== null && ($externalParameter === null || ! is_string($programId))) {
            throw new InvalidArgumentException('Delegated tracking requires an external program referral.');
        }

        $params = Arr::get($attributes, 'params', []);

        if (! is_array($params)) {
            $params = [];
        }

        $subjectMetadata = Arr::get($attributes, 'subject_metadata');

        if (! is_array($subjectMetadata)) {
            $subjectMetadata = null;
        } else {
            $subjectMetadata = TrackingLinkSubjectData::sanitizeMetadata($subjectMetadata);
        }

        if (! \class_exists(CreatePublicLink::class) || ! app()->providerIsLoaded(LinksServiceProvider::class)) {
            throw new LogicException('Install and enable aiarmada/links to create affiliate tracking links.');
        }

        $allowedHosts = AffiliateLinkDestination::allowedHosts($destinationUrl);

        if ($externalParameter !== null || $verifiedHost !== null) {
            if ($externalParameter === null || $verifiedHost === null || mb_trim($verifiedHost) === ''
                || ! is_string($programId) || preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/D', $externalParameter) !== 1) {
                throw new InvalidArgumentException('An external referral requires a verified destination, canonical program and referral parameter.');
            }

            $directParameters = ['aff_link', ...(array) config('affiliates.cookies.query_parameters', ['aff'])];
            $reserved = [...$directParameters, $externalParameter, 'an_click'];
            parse_str((string) parse_url($destinationUrl, PHP_URL_QUERY), $destinationParameters);

            if ($externalParameter === 'an_click' || in_array($externalParameter, $directParameters, true)
                || array_intersect(array_keys($params), $reserved) !== []
                || array_intersect(array_keys($destinationParameters), $reserved) !== []) {
                throw new InvalidArgumentException('External referrals cannot include conflicting attribution parameters.');
            }

            $allowedHosts = [$verifiedHost];
        }

        Validator::make($attributes, [
            'program_id' => ['nullable', 'string', 'uuid'],
            'deactivated_at' => ['nullable', 'date'],
            'tracking_url' => ['prohibited'],
            'short_url' => ['prohibited'],
            'custom_slug' => ['nullable', 'string', 'min:8', 'max:64', 'regex:/^[a-z0-9]+$/'],
            'ttl_seconds' => ['prohibited'],
            'link_style' => ['sometimes', 'string', 'in:short,branded'],
            'link_label' => ['nullable', 'string', 'max:60'],
        ])->validate();

        $connection = (new AffiliateLink)->getConnection();
        if ($connection !== (new Link)->getConnection()) {
            throw new LogicException('Tracking link creation requires a shared database connection.');
        }

        return $connection->transaction(function () use ($affiliateId, $connection, $destinationUrl, $attributes, $programId, $params, $subjectMetadata, $allowedHosts, $externalParameter, $grantId): AffiliateLink {
            $affiliate = app(AffiliateProfileReader::class)->lock($affiliateId, spl_object_id($connection))
                ?? throw new ModelNotFoundException('Affiliate not found.');
            if (! $affiliate->canBeAttributed) {
                throw new AffiliateNotFoundException("Affiliate {$affiliate->code} cannot receive attribution.");
            }

            if (is_string($programId)) {
                if ($grantId !== null) {
                    app(ProgramParticipationReader::class)->lockIssued($grantId, $affiliateId, $programId, CarbonImmutable::now(), spl_object_id($connection));
                } else {
                    $this->programs->lockForTracking($programId, spl_object_id($connection));
                    $this->programs->lockEligibleForTracking($affiliate->reference->id, $programId, spl_object_id($connection), CarbonImmutable::now());
                }
            }

            $affiliateLink = new AffiliateLink([
                'affiliate_id' => $affiliate->reference->id,
                'program_id' => $programId,
                'destination_url' => $destinationUrl,
                'tracking_url' => '',
                'custom_slug' => Arr::get($attributes, 'custom_slug'),
                'campaign' => Arr::get($attributes, 'campaign'),
                'sub_id' => Arr::get($attributes, 'sub_id'),
                'sub_id_2' => Arr::get($attributes, 'sub_id_2'),
                'sub_id_3' => Arr::get($attributes, 'sub_id_3'),
                'subject_type' => Arr::get($attributes, 'subject_type'),
                'subject_key' => Arr::get($attributes, 'subject_key'),
                'subject_id' => Arr::get($attributes, 'subject_id'),
                'subject_instance' => Arr::get($attributes, 'subject_instance'),
                'subject_title_snapshot' => Str::limit((string) Arr::get($attributes, 'subject_title_snapshot', ''), 200, ''),
                'subject_metadata' => $subjectMetadata,
                'origin' => Arr::get($attributes, 'origin'),
                'external_referral_parameter' => $externalParameter,
                'deactivated_at' => Arr::get($attributes, 'deactivated_at'),
            ]);

            $affiliateLink->forceFill(['participation_grant_id' => $grantId]);

            try {
                if (! $affiliateLink->save()) {
                    throw new RuntimeException('Affiliate tracking link creation was vetoed.');
                }
            } catch (UniqueConstraintViolationException $exception) {
                if ($affiliateLink->custom_slug === null) {
                    throw $exception;
                }

                throw ValidationException::withMessages(['custom_slug' => 'The custom slug has already been taken.']);
            }

            $tracked = CreatePublicLink::run(
                [
                    'name' => $attributes['campaign'] ?? $affiliate->name,
                    'destination_url' => $destinationUrl,
                    'parameters' => $externalParameter === null ? array_merge($params, ['aff_link' => (string) $affiliateLink->getKey()]) : $params,
                    'click_reference_parameter' => $externalParameter === null ? null : 'an_click',
                    'subject_type' => $affiliateLink->getMorphClass(),
                    'subject_id' => (string) $affiliateLink->getKey(),
                    'expires_at' => $attributes['expires_at'] ?? null,
                    'max_clicks' => $attributes['max_clicks'] ?? null,
                ],
                $attributes['link_style'] ?? config('affiliates.links.default_style', 'short'),
                $affiliate->handle,
                $attributes['link_label'] ?? $attributes['campaign'] ?? 'link',
                false,
                $allowedHosts,
                $externalParameter === null ? [] : [$externalParameter],
            );

            if (! $affiliateLink->update(['tracking_url' => GenerateLinkUrl::run($tracked)])) {
                throw new RuntimeException('Affiliate tracking URL persistence was vetoed.');
            }

            return $affiliateLink;
        });
    }
}
