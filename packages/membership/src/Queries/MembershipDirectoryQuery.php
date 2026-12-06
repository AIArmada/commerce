<?php

declare(strict_types=1);

namespace AIArmada\Membership\Queries;

use AIArmada\Membership\Data\MembershipDirectoryRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;

final readonly class MembershipDirectoryQuery
{
    public function __construct(private MembershipMembersQuery $members) {}

    /**
     * @param  class-string<Model>  $subjectClass
     * @param  list<string>|null  $roles
     * @return list<string>
     */
    public function subjectIdsFor(string $subjectClass, string $memberId, ?array $roles = null): array
    {
        if (! Str::isUuid($memberId) || $roles === []) {
            return [];
        }

        $subject = new $subjectClass;
        $relation = Relation::noConstraints(fn () => $this->members->relation($subject));
        $memberKey = $relation->getRelated()->getQualifiedKeyName();
        $roleColumn = $relation->qualifyPivotColumn('role');

        return array_values($subject->newQuery()
            ->whereHas('members', static function (Builder $query) use ($memberKey, $memberId, $roles, $roleColumn): void {
                $query->where($memberKey, $memberId)->whereNotNull($roleColumn)->where($roleColumn, '!=', '');

                if ($roles !== null) {
                    $query->whereIn($roleColumn, $roles);
                }
            })
            ->orderBy($subject->getQualifiedKeyName())
            ->pluck($subject->getQualifiedKeyName())
            ->map(static fn (mixed $id): string => (string) $id)->all());
    }

    /** @return list<MembershipDirectoryRecord> */
    public function members(Model $subject): array
    {
        if (! $subject->exists || $subject->newQuery()->whereKey($subject->getKey())->doesntExist()) {
            return [];
        }

        $identity = MembershipIdentityMapper::fromModel($subject);
        $records = [];

        foreach ($this->members->relation($subject)->get() as $member) {
            $role = $this->members->role($member);

            if ($role !== null && $role !== '') {
                $records[] = new MembershipDirectoryRecord($identity, (string) $member->getKey(), $role);
            }
        }

        return $records;
    }
}
