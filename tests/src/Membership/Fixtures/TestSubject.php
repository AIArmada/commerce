<?php

declare(strict_types=1);

namespace AIArmada\Membership\Tests\Fixtures;

use AIArmada\Membership\Traits\HasMembers;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class TestSubject extends Model
{
    use HasMembers;
    use HasUuids;

    public static bool $vetoDeletion = false;

    protected $table = 'test_subjects';

    protected $fillable = ['name'];

    protected static function booted(): void
    {
        static::deleting(static fn (): bool => ! static::$vetoDeletion);
    }
}
