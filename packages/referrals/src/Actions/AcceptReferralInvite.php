<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Actions;

use AIArmada\Referrals\Actions\Results\ReferralInviteLandingResult;
use AIArmada\Referrals\Enums\ReferralInviteLandingOutcome;
use AIArmada\Referrals\Enums\ReferralInviteStatus;
use AIArmada\Referrals\Events\ReferralInviteAccepted;
use AIArmada\Referrals\Exceptions\ReferralInviteNotFoundException;
use AIArmada\Referrals\Models\ReferralInvite;
use AIArmada\Referrals\Support\ReferralContactNormalizer;
use AIArmada\Referrals\Support\ReferralDatabase;
use AIArmada\Referrals\Support\ReferralProgramGuard;
use AIArmada\Referrals\Support\VerifiedReferralContacts;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Lorisleiva\Actions\Concerns\AsAction;

final class AcceptReferralInvite
{
    use AsAction;

    public function handle(string $token, Model $invitee, string $inviteeContact): ReferralInvite
    {
        $hash = app(ReferralContactNormalizer::class)->hash($inviteeContact);
        $result = $this->resolve($token, $invitee, $hash);

        if ($result->outcome !== ReferralInviteLandingOutcome::Accepted || $result->invite === null) {
            throw ReferralInviteNotFoundException::invalid();
        }

        return $result->invite;
    }

    public function land(string $token, Model $invitee): ReferralInviteLandingResult
    {
        return $this->resolve($token, $invitee, null);
    }

    private function resolve(string $token, Model $invitee, ?string $requiredHash): ReferralInviteLandingResult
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
            } catch (ReferralInviteNotFoundException) {
                return new ReferralInviteLandingResult(ReferralInviteLandingOutcome::Unavailable);
            }

            $program = $guard->program((string) $scoped->program_id, true);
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

            $hashes = app(VerifiedReferralContacts::class)->hashes($actor);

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
}
