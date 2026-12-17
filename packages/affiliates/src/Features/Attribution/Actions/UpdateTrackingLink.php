<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Features\Attribution\Data\TrackingLinkSubjectData;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Support\AffiliateLinkDestination;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\TrackingProgramGuard;
use AIArmada\Links\Actions\UpdateLink;
use AIArmada\Links\LinksServiceProvider;
use AIArmada\Links\Models\Link;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final readonly class UpdateTrackingLink
{
    public function __construct(private TrackingProgramGuard $programs) {}

    /** @param array<string, mixed> $attributes */
    public function handle(string $linkId, array $attributes): AffiliateLink
    {
        $this->assertLinksAvailable();

        $connection = (new AffiliateLink)->getConnection();
        if ($connection !== (new Link)->getConnection()) {
            throw new LogicException('Tracking link update requires a shared database connection.');
        }

        Validator::make($attributes, ['program_id' => ['nullable', 'string', 'uuid'], 'deactivated_at' => ['nullable', 'date'], 'destination_url' => ['sometimes', 'required', 'string', 'max:2048'], 'tracking_url' => ['prohibited'], 'short_url' => ['prohibited'], 'custom_slug' => ['prohibited']])->validate();
        $updates = Arr::only($attributes, ['program_id', 'destination_url', 'campaign', 'sub_id', 'sub_id_2', 'sub_id_3', 'deactivated_at']);

        return $connection->transaction(function () use ($linkId, $attributes, $updates, $connection): AffiliateLink {
            $reference = AffiliateLink::query()->findOrFail($linkId);
            $affiliate = app(AffiliateProfileReader::class)->lock($reference->affiliate_id, spl_object_id($connection))
                ?? throw new ModelNotFoundException('Affiliate not found.');
            $link = AffiliateLink::query()->where('affiliate_id', $affiliate->reference->id)->lockForUpdate()->findOrFail($linkId);
            if (array_key_exists('affiliate_id', $attributes) && $attributes['affiliate_id'] !== $link->affiliate_id) {
                throw ValidationException::withMessages(['affiliate_id' => 'An issued link cannot be reassigned.']);
            }
            if ($link->external_referral_parameter !== null
                && ((array_key_exists('program_id', $updates) && $updates['program_id'] !== $link->program_id)
                    || (array_key_exists('destination_url', $updates) && $updates['destination_url'] !== $link->destination_url))) {
                throw new InvalidArgumentException('An issued external referral cannot change its program or destination.');
            }
            if (isset($updates['program_id']) && $updates['program_id'] !== $link->program_id) {
                $this->programs->lockForTracking($updates['program_id'], spl_object_id($link->getConnection()));
                $this->programs->lockEligibleForTracking($affiliate->reference->id, $updates['program_id'], spl_object_id($link->getConnection()), CarbonImmutable::now());
            }
            if (! $affiliate->commercial) {
                unset($updates['destination_url']);
            }
            $destination = $updates['destination_url'] ?? $link->destination_url;
            $tracked = $link->trackedLink()->lockForUpdate()->firstOrFail();
            if ($destination !== $link->destination_url) {
                UpdateLink::run($tracked, ['destination_url' => $destination], false, AffiliateLinkDestination::allowedHosts($destination));
            }
            if (! $link->update($updates)) {
                throw new RuntimeException('Tracking link update was vetoed.');
            }

            return $link;
        });
    }

    public function refreshIdentitySubject(string $affiliateId, string $linkId, TrackingLinkSubjectData $data): AffiliateLink
    {
        $this->assertLinksAvailable();

        $connection = (new AffiliateLink)->getConnection();
        if ($connection !== (new Link)->getConnection()) {
            throw new LogicException('Tracking link refresh requires a shared database connection.');
        }

        return $connection->transaction(function () use ($affiliateId, $linkId, $data, $connection): AffiliateLink {
            $affiliate = app(AffiliateProfileReader::class)->lock($affiliateId, spl_object_id($connection))
                ?? throw new ModelNotFoundException('Affiliate not found.');

            if ($affiliate->commercial || ! $affiliate->canBeAttributed) {
                throw new InvalidArgumentException('Tracking identity is not eligible for subject refresh.');
            }

            $link = AffiliateLink::query()->where('affiliate_id', $affiliateId)->lockForUpdate()->findOrFail($linkId);
            if (! $link->isEnabled() || $link->destination_url !== $data->destinationUrl || $link->origin !== $data->origin
                || $link->custom_slug === null || $link->custom_slug === '') {
                throw new InvalidArgumentException('The issued tracking link does not match the requested active identity and destination.');
            }

            $link->fill([
                'subject_type' => $data->type,
                'subject_key' => $data->key,
                'subject_id' => $data->id,
                'subject_instance' => $data->instance,
                'subject_title_snapshot' => Str::limit($data->title, 200, ''),
                'subject_metadata' => $data->metadata === null ? null : TrackingLinkSubjectData::sanitizeMetadata($data->metadata),
            ]);

            if (! ($link->isDirty() ? $link->save() : $link->touch())) {
                throw new RuntimeException('Tracking link subject refresh was vetoed.');
            }

            $tracked = $link->trackedLink()->lockForUpdate()->first();
            if ($tracked instanceof Link && $tracked->destination_url !== $link->destination_url) {
                UpdateLink::run($tracked, ['destination_url' => $link->destination_url], false, AffiliateLinkDestination::allowedHosts($link->destination_url));
            }

            return $link;
        });
    }

    private function assertLinksAvailable(): void
    {
        if (! \class_exists(UpdateLink::class) || ! app()->providerIsLoaded(LinksServiceProvider::class)) {
            throw new LogicException('Install and enable aiarmada/links to update affiliate tracking links.');
        }
    }
}
