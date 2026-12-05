<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Membership\Contracts\MembershipApplicationNotifier;
use AIArmada\Membership\Enums\ApplicationStatus;
use AIArmada\Membership\Events\MembershipApplicationRejected;
use AIArmada\Membership\Models\MembershipApplication;
use AIArmada\Membership\Queries\MembershipApplicationMapper;
use AIArmada\Membership\Support\MembershipApplicationModel;
use AIArmada\Membership\Support\MembershipSubjectGuard;
use AIArmada\Membership\Support\MembershipUserModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class RejectMembershipApplicationAction
{
    use AsAction;

    public function __construct(
        private readonly MembershipSubjectGuard $guard,
    ) {}

    public function handle(MembershipApplication $application, Model $reviewer, ?string $note = null): void
    {
        MembershipUserModel::assertPersisted($reviewer);

        $note = $this->normalizeNote($note);

        $rejectedApplication = MembershipApplicationModel::make()->getConnection()->transaction(function () use ($application, $note, $reviewer): MembershipApplication {
            $lockedApplication = $this->guard->findApplicationOrFail((string) $application->getKey(), lockForUpdate: true);

            if ($lockedApplication->status !== ApplicationStatus::Pending) {
                throw new RuntimeException('Only pending membership applications can be rejected.');
            }

            if (! $lockedApplication->forceFill([
                'status' => ApplicationStatus::Rejected,
                'reviewer_id' => $reviewer->getKey(),
                'reviewer_note' => $note,
                'reviewed_at' => CarbonImmutable::now(),
            ])->save()) {
                throw new RuntimeException('Membership application rejection was cancelled.');
            }

            return $lockedApplication;
        });

        $rejectedApplication->getConnection()->afterCommit(static function () use ($rejectedApplication): void {
            MembershipApplicationRejected::dispatch($rejectedApplication);

            if ($rejectedApplication->getRawOriginal('applicant_id') !== null && app()->bound(MembershipApplicationNotifier::class)) {
                app(MembershipApplicationNotifier::class)->notifyRejected(MembershipApplicationMapper::snapshot($rejectedApplication));
            }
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
