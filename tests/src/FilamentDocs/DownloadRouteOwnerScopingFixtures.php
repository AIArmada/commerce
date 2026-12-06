<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\FilamentDocs;

use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\FilamentDocs\FilamentDocsServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

final class DownloadRouteOwnerScopingFixtures
{
    public static function configure(): void
    {
        config()->set('docs.owner.enabled', true);
        config()->set('docs.owner.include_global', false);

        app()->register(FilamentDocsServiceProvider::class);

        config()->set('docs.storage.disk', 'local');
        Storage::fake('local');
        Gate::define('document.view', static fn (): bool => true);

        app()->scoped(OwnerResolverInterface::class, static fn (): OwnerResolverInterface => new class implements OwnerResolverInterface
        {
            public function resolve(): ?RecordReference
            {
                $user = auth()->user();

                return EloquentRecordReference::fromModel($user instanceof Model ? $user : null);
            }
        });
    }
}
