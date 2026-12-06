<?php

declare(strict_types=1);

it('enforces engagement migration schema conventions', function (): void {
    $dir = __DIR__ . '/../../../packages/engagement/database/migrations/';
    $files = glob($dir . '*.php');
    expect($files)->not->toBeEmpty();

    foreach ($files as $file) {
        $content = file_get_contents($file);

        expect($content)->not->toContain('softDeletes')
            ->and($content)->not->toContain('softDeletesTz')
            ->and($content)->not->toContain("foreign('")
            ->and($content)->not->toContain('constrained(');

        if (str_contains($content, 'Schema::create(')) {
            expect($content)->toContain("uuid('id')->primary()");
        }
    }
});
