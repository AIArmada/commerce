<?php

declare(strict_types=1);

use AIArmada\Contacting\Features\ContactMethods\Actions\BuildContactLinksAction;
use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;
use AIArmada\Contacting\Features\Snapshots\Models\ContactSnapshot;
use AIArmada\Contacting\Features\SocialProfiles\Models\SocialProfile;

test('BuildContactLinksAction returns null for empty contact methods', function (): void {
    $action = new BuildContactLinksAction;

    $links = $action->execute([]);
    expect($links->mailtoUrl)->toBeNull();
    expect($links->telUrl)->toBeNull();
    expect($links->whatsappUrl)->toBeNull();
    expect($links->websiteUrl)->toBeNull();
    expect($links->links)->toBe([]);
});

test('migrations have no forbidden patterns', function (): void {
    $migrationPath = realpath(__DIR__ . '/../../../packages/contacting/database/migrations');
    $files = glob("$migrationPath/*.php");

    expect($files)->not->toBeEmpty();

    foreach ($files as $file) {
        $content = file_get_contents($file);
        expect($content)->not->toContain('->constrained(');
        expect($content)->not->toContain('->cascadeOnDelete(');
    }
});

test('contact models do not mass assign owner columns', function (string $modelClass): void {
    $model = new $modelClass([
        'owner_type' => 'attacker',
        'owner_id' => 'attacker-id',
    ]);

    expect($model->owner_type)->toBeNull()
        ->and($model->owner_id)->toBeNull();
})->with([
    ContactMethod::class,
    ContactSnapshot::class,
    SocialProfile::class,
]);
