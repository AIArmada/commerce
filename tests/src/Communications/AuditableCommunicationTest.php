<?php

declare(strict_types=1);

use AIArmada\Communications\Features\Templates\Models\CommunicationTemplateVersion;
use AIArmada\Communications\Integrations\LaravelAuditing\AuditableCommunication;
use AIArmada\Communications\Runtime\TemplateRelationModels;
use Illuminate\Database\Eloquent\Model;

it('initializes audit metadata and enables auditing only for configured models', function (): void {
    $model = new class extends Model
    {
        use AuditableCommunication;
    };

    expect($model->getCasts()['metadata'] ?? null)->toBe('array');

    $relations = Mockery::mock(TemplateRelationModels::class);
    $relations->shouldReceive('template')->andReturn($model::class);
    $relations->shouldReceive('version')->andReturn(CommunicationTemplateVersion::class);
    app()->instance(TemplateRelationModels::class, $relations);

    config()->set('communications.integrations.laravel_auditing.enabled', false);
    expect($model->shouldAudit())->toBeFalse();

    config()->set('communications.integrations.laravel_auditing.enabled', true);
    expect($model->shouldAudit())->toBeTrue();

    $other = new class extends Model
    {
        use AuditableCommunication;
    };

    expect($other->shouldAudit())->toBeFalse();
});
