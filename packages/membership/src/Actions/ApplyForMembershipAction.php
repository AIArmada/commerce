<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Membership\Contracts\MembershipApplicationNotifier;
use AIArmada\Membership\Enums\ApplicationStatus;
use AIArmada\Membership\Events\MembershipApplicationSubmitted;
use AIArmada\Membership\Exceptions\PendingApplicationExistsException;
use AIArmada\Membership\Models\MembershipApplication;
use AIArmada\Membership\Persistence\MembershipUniqueViolation;
use AIArmada\Membership\Queries\MembershipApplicationMapper;
use AIArmada\Membership\Support\LockedMembershipSubject;
use AIArmada\Membership\Support\MembershipApplicationModel;
use AIArmada\Membership\Support\MembershipRequestConflictGuard;
use AIArmada\Membership\Support\MembershipSubjectGuard;
use AIArmada\Membership\Support\MembershipUserModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;
use ValueError;

final class ApplyForMembershipAction
{
    private const string UNIQUE_INDEX = 'membership_applications_pending_unique';

    use AsAction;

    public function __construct(
        private readonly MembershipSubjectGuard $subjectGuard,
        private readonly MembershipRequestConflictGuard $conflicts,
    ) {}

    /** @param array<string, mixed> $meta */
    public function handle(Model $subject, Model $user, string $justification, array $meta = []): MembershipApplication
    {
        MembershipUserModel::assertPersisted($user);

        $this->subjectGuard->validate($subject);

        $justification = mb_trim($justification);

        if ($justification === '') {
            throw new ValueError('Justification cannot be empty.');
        }

        if (mb_strlen($justification) > 5000) {
            throw new ValueError('Justification must not exceed 5000 characters.');
        }

        $this->assertMetaWithinLimits($meta);

        $subjectType = $subject->getMorphClass();
        $subjectId = (string) $subject->getKey();
        $applicantId = (string) $user->getKey();
        $connection = MembershipApplicationModel::make()->getConnection();

        if ($connection !== $subject->getConnection() || $connection !== $user->getConnection()) {
            throw new RuntimeException('Membership applications and their subject must share a database connection.');
        }

        try {
            $application = LockedMembershipSubject::run($subject, function (LockedMembershipSubject $locked) use ($applicantId, $justification, $meta, $subjectId, $subjectType, $user): MembershipApplication {
                $this->subjectGuard->validate($locked->subject());
                $user = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

                $existing = $this->pendingApplicationQuery($subjectType, $subjectId, $applicantId)
                    ->lockForUpdate()
                    ->first();

                if ($existing instanceof MembershipApplication) {
                    throw new PendingApplicationExistsException('There is already a pending membership application.');
                }

                $this->conflicts->assertApplicationAvailable($locked, $user);

                $application = MembershipApplicationModel::make();
                $application->fill([
                    'subject_type' => $subjectType,
                    'subject_id' => $subjectId,
                    'applicant_id' => $applicantId,
                    'justification' => $justification,
                    'meta' => $meta,
                ]);
                $application->forceFill(['status' => ApplicationStatus::Pending]);
                if (! $application->save()) {
                    throw new RuntimeException('Membership application submission was cancelled.');
                }

                return $application;
            });
        } catch (QueryException $exception) {
            if (! $this->isApplicationUniquenessViolation($exception)) {
                throw $exception;
            }

            throw new PendingApplicationExistsException('There is already a pending membership application.', previous: $exception);
        }

        $connection->afterCommit(static function () use ($application): void {
            MembershipApplicationSubmitted::dispatch($application);

            if (app()->bound(MembershipApplicationNotifier::class)) {
                app(MembershipApplicationNotifier::class)->notifySubmitted(MembershipApplicationMapper::snapshot($application));
            }
        });

        return $application;
    }

    /**
     * @return Builder<MembershipApplication>
     */
    private function pendingApplicationQuery(string $subjectType, string $subjectId, string $applicantId): Builder
    {
        return MembershipApplicationModel::make()->newQuery()
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->where('applicant_id', $applicantId)
            ->where('status', ApplicationStatus::Pending);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function assertMetaWithinLimits(array $meta): void
    {
        if (count($meta, COUNT_RECURSIVE) > 50) {
            throw new InvalidArgumentException('Application metadata must not exceed 50 entries.');
        }

        $encoded = json_encode($meta, 0, 8);

        if ($encoded === false || mb_strlen($encoded, '8bit') > 65535) {
            throw new InvalidArgumentException('Application metadata must not exceed 65535 bytes and 8 nested levels.');
        }
    }

    private function isApplicationUniquenessViolation(QueryException $exception): bool
    {
        if (! MembershipUniqueViolation::matches($exception)) {
            return false;
        }

        $message = MembershipUniqueViolation::detail($exception);

        if (str_contains($message, self::UNIQUE_INDEX)) {
            return true;
        }

        $tableName = mb_strtolower(MembershipApplicationModel::make()->getTable());

        return str_contains($message, $tableName)
            && str_contains($message, 'subject_type')
            && str_contains($message, 'subject_id')
            && str_contains($message, 'applicant_id')
            && str_contains($message, 'status')
            && str_contains($message, 'pending_guard');
    }
}
