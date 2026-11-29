<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Membership\Contracts\MembershipApplicationNotifier;
use AIArmada\Membership\Enums\ApplicationStatus;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Events\MembershipApplicationApproved;
use AIArmada\Membership\Models\MembershipApplication;
use AIArmada\Membership\Queries\MembershipApplicationMapper;
use AIArmada\Membership\Support\LockedMembershipSubject;
use AIArmada\Membership\Support\MembershipSubjectGuard;
use AIArmada\Membership\Support\MembershipUserModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class ApproveMembershipApplicationAction
{
    use AsAction;

    public function __construct(
        private readonly MembershipSubjectGuard $guard,
    ) {}

    public function handle(MembershipApplication $application, Model $reviewer, MemberRole $role, ?string $note = null): void
    {
        MembershipUserModel::assertPersisted($reviewer);

        $note = $this->normalizeNote($note);

        $guardedApplication = $this->guard->findApplicationOrFail((string) $application->getKey());
        $subject = $guardedApplication->subject;

        if (! $subject instanceof Model) {
            throw new RuntimeException('Cannot approve a membership application whose subject no longer exists.');
        }

        LockedMembershipSubject::run($subject, function (LockedMembershipSubject $locked) use ($guardedApplication, $note, $reviewer, $role): void {
            $lockedSubject = $locked->subject();
            $this->guard->validate($lockedSubject);

            if ($guardedApplication->getConnection() !== $lockedSubject->getConnection()) {
                throw new RuntimeException('Membership applications and their subject must share a database connection.');
            }

            $lockedApplication = $guardedApplication->newQuery()
                ->lockForUpdate()
                ->whereKey($guardedApplication->getKey())
                ->firstOrFail();

            if ($lockedApplication->subject_type !== $lockedSubject->getMorphClass() || (string) $lockedApplication->subject_id !== (string) $lockedSubject->getKey()) {
                throw new RuntimeException('Membership request subject changed during processing.');
            }

            if ($lockedApplication->status !== ApplicationStatus::Pending) {
                throw new RuntimeException('Only pending membership applications can be approved.');
            }

            $applicant = $lockedApplication->applicant;

            if (! $applicant instanceof Model) {
                throw new RuntimeException('Cannot approve a membership application whose applicant no longer exists.');
            }

            if (! $lockedApplication->forceFill([
                'status' => ApplicationStatus::Approved,
                'granted_role' => $role->spatieRoleName(),
                'reviewer_id' => $reviewer->getKey(),
                'reviewer_note' => $note,
                'reviewed_at' => CarbonImmutable::now(),
            ])->save()) {
                throw new RuntimeException('Membership application approval was cancelled.');
            }

            AddMemberAction::make()->handle($locked, $applicant, $role, requireNew: true);

            $lockedSubject->getConnection()->afterCommit(static function () use ($lockedApplication): void {
                MembershipApplicationApproved::dispatch($lockedApplication);

                if (app()->bound(MembershipApplicationNotifier::class)) {
                    app(MembershipApplicationNotifier::class)->notifyApproved(MembershipApplicationMapper::snapshot($lockedApplication));
                }
            });
        });
    }

    private function normalizeNote(?string $note): ?string
    {
        if ($note === null) {
            return null;
        }

        $note = mb_trim($note);

        if (mb_strlen($note) > 5000) {
            throw new InvalidArgumentException('The reviewer note must not exceed 5000 characters.');
        }

        return $note;
    }
}
