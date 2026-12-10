<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\ReferenceData\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class Language extends Model
{
    use HasUuids;

    protected $fillable = ['code', 'name', 'native', 'dir'];

    protected $table = 'languages';
}
