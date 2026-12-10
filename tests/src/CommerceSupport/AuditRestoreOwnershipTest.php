<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;
use OwenIt\Auditing\Models\Audit;

it('requires the owning feature action to restore audited state', function (): void {
    $model = new class extends Model implements AuditableContract
    {
        use HasCommerceAudit;

        protected $guarded = [];
    };

    expect(fn () => $model->restoreToAuditState(new Audit))
        ->toThrow(LogicException::class);
});
