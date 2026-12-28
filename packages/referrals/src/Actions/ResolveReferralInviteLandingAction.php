<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Actions;

use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\Referrals\Actions\Results\ReferralInviteLandingResult;
use AIArmada\Referrals\Contracts\VerifiedReferralContactReader;
use AIArmada\Referrals\Enums\ReferralInviteLandingOutcome;
use AIArmada\Referrals\Enums\ReferralInviteStatus;
use AIArmada\Referrals\Events\ReferralInviteAccepted;
use AIArmada\Referrals\Exceptions\ReferralInviteNotFoundException;
use AIArmada\Referrals\Models\ReferralInvite;
use AIArmada\Referrals\Support\ReferralContactNormalizer;
use AIArmada\Referrals\Support\ReferralDatabase;
use AIArmada\Referrals\Support\ReferralProgramGuard;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;
use LogicException;

final readonly class ResolveReferralInviteLandingAction
{
    public function __construct(
        private VerifiedReferralContactReader $contacts,
        private ReferralContactNormalizer $normalizer,
    ) {}

    public function handle(string $token, Model $invitee, ?string $requiredHash = null): ReferralInviteLandingResult
    {
        $connection = ReferralDatabase::connection();

        if (! $invitee->exists || $invitee->getKey() === null || $invitee->getConnection() !== $connection) {
            throw new LogicException('A persisted invitee on the referral database connection is required.');
        }

        return $connection->transaction(function () use ($token, $invitee, $requiredHash): ReferralInviteLandingResult {
            $actor = $invitee->newQuery()->whereKey($invitee->getKey())->lockForUpdate()->firstOrFail();
            $guard = app(ReferralProgramGuard::class);

            try {
                $scoped = $guard->inviteByToken($token);
            } catch (ReferralInviteNotFoundException | ModelNotFoundException | NoCurrentOwnerException | AuthorizationException) {
                return new ReferralInviteLandingResult(ReferralInviteLandingOutcome::Unavailable);
            }

            try {
                $program = $guard->program((string) $scoped->program_id, true);
            } catch (ModelNotFoundException | NoCurrentOwnerException | AuthorizationException) {
                return new ReferralInviteLandingResult(ReferralInviteLandingOutcome::Unavailable);
            }
            $invite = ReferralInvite::query()
                ->where('program_id', $program->getKey())
                ->whereKey($scoped->getKey())
                ->lockForUpdate()
                ->first();

            if ($invite === null || ! hash_equals((string) $invite->token_hash, hash('sha256', $token))) {
                return new ReferralInviteLandingResult(ReferralInviteLandingOutcome::Unavailable);
            }

            $now = CarbonImmutable::now();

            if ($invite->status === ReferralInviteStatus::Revoked) {
                return new ReferralInviteLandingResult(ReferralInviteLandingOutcome::Revoked, $invite);
            }

            if ($invite->isExpiredAt($now)) {
                return new ReferralInviteLandingResult(ReferralInviteLandingOutcome::Expired, $invite);
            }

            if ($invite->status !== ReferralInviteStatus::Pending) {
                return new ReferralInviteLandingResult(ReferralInviteLandingOutcome::AlreadyClaimed, $invite);
            }

            if (! $program->isActiveAt($now)) {
                return new ReferralInviteLandingResult(ReferralInviteLandingOutcome::ProgramInactive, $invite);
            }

            if ($invite->referrer_type === $actor->getMorphClass() && (string) $invite->referrer_id === (string) $actor->getKey()) {
                return new ReferralInviteLandingResult(ReferralInviteLandingOutcome::SelfInvite, $invite);
            }

            $hashes = $this->verifiedHashes($actor);

            if ($hashes === []) {
                return new ReferralInviteLandingResult(ReferralInviteLandingOutcome::NoVerifiedContact, $invite);
            }

            foreach ($hashes as $hash) {
                if (($requiredHash !== null && ! hash_equals($requiredHash, $hash))
                    || ! hash_equals((string) $invite->invitee_hash, $hash)) {
                    continue;
                }

                $invite->forceFill([
                    'accepted_by_type' => $actor->getMorphClass(),
                    'accepted_by_id' => (string) $actor->getKey(),
                    'status' => ReferralInviteStatus::Accepted,
                    'accepted_at' => $now,
                ]);

                if (! $invite->save()) {
                    throw new LogicException('Referral invite acceptance was cancelled.');
                }

                ReferralInviteAccepted::dispatch($invite);

                return new ReferralInviteLandingResult(ReferralInviteLandingOutcome::Accepted, $invite);
            }

            return new ReferralInviteLandingResult(ReferralInviteLandingOutcome::ContactMismatch, $invite);
        });
    }

    /** @return list<string> */
    private function verifiedHashes(Model $actor): array
    {
        $hashes = [];

        foreach ($this->contacts->contacts($actor->getMorphClass(), (string) $actor->getKey()) as $contact) {
            try {
                $hashes[] = $this->normalizer->hash($contact);
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return array_values(array_unique($hashes));
    }
}
