<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\Jnt\Features\Orders\Models\JntOrder;
use AIArmada\Jnt\Features\Orders\Models\JntOrderItem;
use AIArmada\Jnt\Features\Orders\Models\JntOrderParcel;
use AIArmada\Jnt\Features\Tracking\Actions\StoreJntWebhookLog;
use AIArmada\Jnt\Features\Tracking\Models\JntTrackingEvent;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OwenIt\Auditing\Contracts\Auditable;

it('jnt order aggregate models are auditable and activity loggable', function (): void {
    $models = [JntOrder::class, JntOrderItem::class, JntOrderParcel::class];

    foreach ($models as $model) {
        $traits = class_uses_recursive($model);

        expect($traits)->toContain(HasCommerceAudit::class)
            ->and($traits)->toContain(LogsCommerceActivity::class)
            ->and(in_array(Auditable::class, class_implements($model), true))->toBeTrue();
    }
});

it('jnt tracking models are activity loggable only', function (): void {
    $models = [JntTrackingEvent::class];

    foreach ($models as $model) {
        $traits = class_uses_recursive($model);

        expect($traits)->toContain(LogsCommerceActivity::class)
            ->and($traits)->not->toContain(HasCommerceAudit::class)
            ->and(in_array(Auditable::class, class_implements($model), true))->toBeFalse();
    }
});

it('jnt webhook log writes are activity logged', function (): void {
    config(['jnt.owner.enabled' => false, 'activitylog.enabled' => true]);

    if (! Schema::hasTable('activity_log')) {
        Schema::create('activity_log', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('log_name')->nullable();
            $table->text('description');
            $table->nullableMorphs('subject');
            $table->string('event')->nullable();
            $table->nullableMorphs('causer');
            $table->jsonb('properties')->nullable();
            $table->timestampsTz();
        });
    }

    app(StoreJntWebhookLog::class)->handle([
        'tracking_number' => 'TRK-ACTIVITY',
        'payload' => ['provider' => 'jnt'],
    ]);

    $entry = DB::table('activity_log')->where('description', 'JntWebhookLog was created')->first();

    expect($entry)->not->toBeNull()
        ->and($entry->log_name)->toBe('commerce');

    $properties = json_decode((string) $entry->properties, true);

    expect($properties['attributes']['tracking_number'])->toBe('TRK-ACTIVITY');
});
