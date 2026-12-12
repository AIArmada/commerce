<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use OwenIt\Auditing\Contracts\Auditable;
use OwenIt\Auditing\Models\Audit;

beforeEach(function (): void {
    Schema::dropIfExists('test_auditable_models');
    Schema::create('test_auditable_models', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('password')->nullable();
        $table->string('status')->default('active');
        $table->timestamps();
    });
});

afterEach(function (): void {
    Schema::dropIfExists('test_auditable_models');
});

/**
 * Create a test model with custom audit configuration.
 */
function createAuditableModel(array $auditInclude = []): Model
{
    return new class($auditInclude) extends Model implements Auditable
    {
        use HasCommerceAudit;

        protected $table = 'test_auditable_models';

        protected $fillable = ['name', 'email', 'password', 'status'];

        public function __construct(array $customAuditInclude = [])
        {
            parent::__construct();
            if (! empty($customAuditInclude)) {
                $this->auditInclude = $customAuditInclude;
            }
        }
    };
}

it('returns explicit audit include list and respects it', function (): void {
    $model = createAuditableModel(['name', 'email', 'status']);

    expect($model->getAuditInclude())->toBe(['name', 'email', 'status'])
        ->and($model->isAuditableAttribute('name'))->toBeTrue()
        ->and($model->isAuditableAttribute('email'))->toBeTrue()
        ->and($model->isAuditableAttribute('status'))->toBeTrue()
        ->and($model->isAuditableAttribute('password'))->toBeFalse();
});

it('returns audit exclude list with sensitive fields merged', function (): void {
    $model = createAuditableModel();
    $excludeList = $model->getAuditExclude();

    expect($excludeList)->toContain('password', 'credit_card', 'cvv', 'ssn', 'email', 'phone', 'name', 'postcode')
        ->and($model->isAuditableAttribute('email'))->toBeFalse()
        ->and($model->isAuditableAttribute('status'))->toBeTrue()
        ->and($model->isAuditableAttribute('password'))->toBeFalse()
        ->and($model->isAuditableAttribute('name'))->toBeFalse();
});

it('returns audit threshold', function (): void {
    $model = createAuditableModel();

    expect($model->getAuditThreshold())->toBe(100);
});

it('redacts sensitive fields in audit transformation', function (): void {
    $model = createAuditableModel();

    $data = [
        'old_values' => [
            'name' => 'Old Name',
            'email' => 'old@example.com',
            'password' => 'secret123',
            'credit_card' => '4111111111111111',
        ],
        'new_values' => [
            'name' => 'New Name',
            'email' => 'new@example.com',
            'password' => 'newsecret456',
        ],
    ];

    $transformed = $model->transformAudit($data);

    expect($transformed['old_values']['name'])->toBe('[REDACTED]');
    expect($transformed['old_values']['email'])->toBe('[REDACTED]');
    expect($transformed['old_values']['password'])->toBe('[REDACTED]');
    expect($transformed['old_values']['credit_card'])->toBe('[REDACTED]');
    expect($transformed['new_values']['name'])->toBe('[REDACTED]');
    expect($transformed['new_values']['email'])->toBe('[REDACTED]');
    expect($transformed['new_values']['password'])->toBe('[REDACTED]');
});

it('adds commerce tags to audit data', function (): void {
    $model = createAuditableModel();

    $data = [
        'old_values' => ['name' => 'Old'],
        'new_values' => ['name' => 'New'],
    ];

    $transformed = $model->transformAudit($data);

    // Spatie Auditing stores tags as comma-separated string
    expect($transformed['tags'])->toBe('commerce');
});

it('includes default sensitive fields', function (): void {
    $model = createAuditableModel();
    $reflectionMethod = new ReflectionMethod($model, 'getSensitiveFields');
    $sensitiveFields = $reflectionMethod->invoke($model);

    expect($sensitiveFields)->toContain('password');
    expect($sensitiveFields)->toContain('password_hash');
    expect($sensitiveFields)->toContain('remember_token');
    expect($sensitiveFields)->toContain('api_key');
    expect($sensitiveFields)->toContain('secret');
    expect($sensitiveFields)->toContain('credit_card');
    expect($sensitiveFields)->toContain('card_number');
    expect($sensitiveFields)->toContain('cvv');
    expect($sensitiveFields)->toContain('ssn');
    expect($sensitiveFields)->toContain('tax_id');
});

it('does not restore audit values belonging to another record or model type', function (): void {
    $model = createAuditableModel();
    $model->fill(['name' => 'First', 'email' => 'first@example.test', 'status' => 'active'])->save();
    $other = createAuditableModel();
    $other->fill(['name' => 'Second', 'email' => 'second@example.test', 'status' => 'active'])->save();

    $audit = new Audit([
        'auditable_type' => $other->getMorphClass(),
        'auditable_id' => $other->getKey(),
        'old_values' => ['status' => 'inactive'],
    ]);

    expect($model->restoreToAuditState($audit))->toBeFalse()
        ->and($model->refresh()->status)->toBe('active');

    $audit->auditable_id = $model->getKey();
    $audit->auditable_type = 'other-model';

    expect($model->restoreToAuditState($audit))->toBeFalse()
        ->and($model->refresh()->status)->toBe('active');
});

it('restores only non-sensitive fillable values from its own audit', function (): void {
    $model = createAuditableModel(['status', 'password']);
    $model->fill(['name' => 'Current', 'email' => 'current@example.test', 'password' => 'current-secret', 'status' => 'active'])->save();

    $audit = new Audit([
        'auditable_type' => $model->getMorphClass(),
        'auditable_id' => $model->getKey(),
        'old_values' => ['status' => 'inactive', 'password' => '[REDACTED]', 'name' => '[REDACTED]'],
        'new_values' => ['status' => 'active'],
    ]);

    expect($model->restoreToAuditState($audit))->toBeTrue()
        ->and($model->refresh()->status)->toBe('inactive')
        ->and($model->password)->toBe('current-secret')
        ->and($model->name)->toBe('Current')
        ->and($model->restoreToAuditState($audit, false))->toBeTrue()
        ->and($model->refresh()->status)->toBe('active');

    $audit->old_values = ['password' => '[REDACTED]', 'name' => '[REDACTED]'];

    expect($model->restoreToAuditState($audit))->toBeFalse()
        ->and($model->refresh()->password)->toBe('current-secret');

    $audit->old_values = null;

    expect($model->restoreToAuditState($audit))->toBeFalse()
        ->and($model->refresh()->status)->toBe('active');
});

it('restores an integer-keyed model from a string audit identity only when the key matches', function (): void {
    $model = createAuditableModel();
    $model->fill(['name' => 'Current', 'email' => 'current@example.test', 'status' => 'active'])->save();
    $audit = new Audit([
        'auditable_type' => $model->getMorphClass(),
        'auditable_id' => (string) $model->getKey(),
        'old_values' => ['status' => 'inactive'],
    ]);

    expect($model->getKey())->toBeInt()
        ->and($model->restoreToAuditState($audit))->toBeTrue()
        ->and($model->refresh()->status)->toBe('inactive');

    $audit->old_values = ['status' => 'active'];
    $audit->auditable_id = (string) ((int) $model->getKey() + 1);

    expect($model->restoreToAuditState($audit))->toBeFalse();

    $audit->auditable_id = null;

    expect($model->restoreToAuditState($audit))->toBeFalse()
        ->and($model->refresh()->status)->toBe('inactive');
});
