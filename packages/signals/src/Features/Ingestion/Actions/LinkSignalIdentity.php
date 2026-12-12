<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Api\IdentityLinkAdministration;
use AIArmada\Signals\Features\Ingestion\Queries\ReadSignalConsent;
use AIArmada\Signals\Features\Ingestion\Support\ConsentProof;
use AIArmada\Signals\Features\Ingestion\Support\SignalOwnershipGuard;
use AIArmada\Signals\Support\RecordingTransaction;
use AIArmada\Signals\Support\SignalIdentifier;
use InvalidArgumentException;

final readonly class LinkSignalIdentity implements IdentityLinkAdministration
{
    public function __construct(
        private IdentifySignalIdentity $identities,
        private ManageSignalConsent $consents,
        private ReadSignalConsent $grants,
    ) {}

    public function link(string $propertyId, string $subject, string $consentToken, string $accountReference, string $anonymousId): string
    {
        if (SignalIdentifier::normalize($accountReference) !== $accountReference || SignalIdentifier::normalize($anonymousId) !== $anonymousId
            || preg_match('/\A[a-f0-9]{64}\z/', $consentToken) !== 1) {
            throw new InvalidArgumentException('Invalid Signals identity link reference.');
        }

        $owner = SignalOwnershipGuard::resolveOwnerOrFail('link signal identity');
        $property = SignalOwnershipGuard::findPropertyOrFail($propertyId, $owner);
        $subjectHash = $this->consents->subjectHash($property->id, $subject);

        return RecordingTransaction::run(function () use ($property, $subjectHash, $consentToken, $accountReference, $anonymousId): string {
            $grant = $this->grants->lock($property, ['consent_token' => $consentToken], 'identity_linkage');
            $revision = $grant->revision();

            if ($grant->token_hash === null || ! hash_equals($grant->token_hash, hash('sha256', $consentToken))
                || ! hash_equals($grant->subject_hash, $subjectHash) || $revision === null) {
                throw new SignalConsentDenied;
            }

            return $this->identities->handle(
                $property,
                ['external_id' => $accountReference, 'anonymous_id' => $anonymousId],
                proof: new ConsentProof($grant->id, $revision),
            )->id;
        }, attempts: 5, connection: $property->getConnection());
    }
}
