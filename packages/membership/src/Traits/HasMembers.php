<?php

declare(strict_types=1);

namespace AIArmada\Membership\Traits;

use AIArmada\Authz\Features\Authorization\Actions\DeleteScopeForModel;
use AIArmada\Membership\Actions\CancelPendingMembershipRequestsAction;
use AIArmada\Membership\Actions\SyncMembershipRolesAction;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Models\MembershipApplication;
use AIArmada\Membership\Models\MembershipInvitation;
use AIArmada\Membership\Queries\MembershipMembersQuery;
use AIArmada\Membership\Support\MembershipApplicationModel;
use AIArmada\Membership\Support\MembershipInvitationModel;
use AIArmada\Membership\Support\MembershipSubjectDeletionVetoed;
use AIArmada\Membership\Support\MembershipUserModel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Str;
use LogicException;

/**
 * @mixin Model
 *
 * @phpstan-require-extends Model
 *
 * @template TUser of \Illuminate\Contracts\Auth\Authenticatable
 *
 * @property-read Collection<int, TUser> $members
 * @property-read Collection<int, MembershipApplication> $applications
 * @property-read Collection<int, MembershipInvitation> $invitations
 *
 * Deleting a subject cancels all pending applications and revokes all pending
 * invitations, including records from other owner scopes, in the same
 * transaction as the delete. The trait wraps a plain delete() so a vetoing
 * deleting listener or a failed child update rolls the whole unit back;
 * callers already inside a transaction keep that transaction as the unit.
 * The subject row is locked first so concurrent apply/invite traffic uses the
 * same lock order. Terminal application and invitation history is preserved.
 * Managed Authz scopes, mapped member roles, and member pivots are removed
 * in the subject deletion transaction; user records are preserved.
 */
trait HasMembers
{
    public function delete(): ?bool
    {
        try {
            return $this->getConnection()->transaction(function (): bool {
                $deleted = parent::delete();

                if ($deleted !== true) {
                    throw new MembershipSubjectDeletionVetoed('Subject deletion was vetoed by a model listener.');
                }

                if (config('authz.scopes.enabled', false)) {
                    app(DeleteScopeForModel::class)->execute($this);
                }

                return true;
            });
        } catch (MembershipSubjectDeletionVetoed) {
            return false;
        }
    }

    public static function bootHasMembers(): void
    {
        static::deleting(function (self $subject): void {
            if ($subject->getConnection()->transactionLevel() === 0) {
                throw new LogicException('Deleting a HasMembers subject requires an active transaction; call the model delete() method so the trait can provide one.');
            }

            app(CancelPendingMembershipRequestsAction::class)->handle($subject);
            $members = app(MembershipMembersQuery::class);
            $roleSync = app(SyncMembershipRolesAction::class);
            $relation = $members->relation($subject);
            $related = $relation->getRelated();

            foreach ($relation->lazyById(200, $related->getQualifiedKeyName(), $related->getKeyName()) as $member) {
                $role = MemberRole::fromSpatieRoleName((string) $members->role($member));
                if ($role !== null) {
                    $roleSync->revokeFromUser($subject, $member, $role);
                }

                if ($relation->detach($member->getKey()) !== 1) {
                    throw new MembershipSubjectDeletionVetoed('Subject member deletion was vetoed.');
                }
            }
        });
    }

    public function members(): BelongsToMany
    {
        $userModel = MembershipUserModel::resolve();

        return $this->belongsToMany(
            $userModel,
            $this->membersTable(),
        )->withPivot(['role', 'joined_at'])->withTimestamps();
    }

    public function membersTable(): string
    {
        return Str::snake(class_basename($this)) . (string) config('membership.pivot.table_suffix', '_members');
    }

    public function applications(): MorphMany
    {
        return $this->morphMany(MembershipApplicationModel::resolve(), 'subject');
    }

    /** @return MorphMany<MembershipInvitation, $this> */
    public function invitations(): MorphMany
    {
        return $this->morphMany(MembershipInvitationModel::resolve(), 'subject');
    }
}
