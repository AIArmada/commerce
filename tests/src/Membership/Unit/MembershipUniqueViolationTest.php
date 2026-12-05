<?php

declare(strict_types=1);

use AIArmada\Membership\Persistence\MembershipUniqueViolation;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;

it('distinguishes PostgreSQL duplicate keys from other integrity violations', function (): void {
    $sql = 'insert into membership_applications (subject_type, subject_id, applicant_id, status) values (?, ?, ?, ?)';

    $foreignKey = new PDOException('Foreign key violation', 23503);
    $foreignKey->errorInfo = ['23503', 7, 'Foreign key violation'];
    $notNull = new PDOException('Not null violation', 23502);
    $notNull->errorInfo = ['23502', 7, 'Not null violation'];
    $duplicate = new PDOException('Duplicate key value violates unique constraint', 23505);
    $duplicate->errorInfo = ['23505', 7, $duplicate->getMessage()];

    expect(MembershipUniqueViolation::matches(new QueryException('pgsql', $sql, [], $foreignKey)))->toBeFalse()
        ->and(MembershipUniqueViolation::matches(new QueryException('pgsql', $sql, [], $notNull)))->toBeFalse()
        ->and(MembershipUniqueViolation::matches(new QueryException('pgsql', $sql, [], $duplicate)))->toBeTrue()
        ->and(MembershipUniqueViolation::matches(new UniqueConstraintViolationException('pgsql', $sql, [], $duplicate)))->toBeTrue()
        ->and(MembershipUniqueViolation::detail(new QueryException('pgsql', $sql, [], $foreignKey)))->toBe('foreign key violation');
});
