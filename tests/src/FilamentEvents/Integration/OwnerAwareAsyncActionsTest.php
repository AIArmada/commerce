<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Venues\Models\Venue;
use AIArmada\FilamentEvents\EntryPoints\Exporters\Jobs\OwnerAwareExportCsv;
use AIArmada\FilamentEvents\EntryPoints\Exporters\Jobs\OwnerAwarePrepareCsvExport;
use AIArmada\FilamentEvents\EntryPoints\Importers\Jobs\OwnerAwareImportCsv;
use AIArmada\FilamentEvents\Resources\EventSessionResource;
use AIArmada\FilamentEvents\Resources\VenueResource;
use AIArmada\FilamentEvents\Support\OwnerContextOptions;
use Filament\Actions\ExportAction;
use Filament\Actions\Exports\Jobs\ExportCsv;
use Filament\Actions\Exports\Jobs\PrepareCsvExport;
use Filament\Actions\ImportAction;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    app()->bind(Authenticatable::class, User::class);

    if (! Schema::hasTable('imports')) {
        Schema::create('imports', function (Blueprint $table): void {
            $table->id();
            $table->timestamp('completed_at')->nullable();
            $table->string('file_name')->nullable();
            $table->string('file_path')->nullable();
            $table->string('importer');
            $table->unsignedInteger('processed_rows')->default(0);
            $table->unsignedInteger('total_rows');
            $table->unsignedInteger('successful_rows')->default(0);
            $table->uuid('user_id')->nullable();
            $table->timestamps();
        });
    }
});

final class OwnerContextProbeImporter extends Importer
{
    public static ?string $resolvedOwnerId = null;

    public static bool $wasExplicitGlobal = false;

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('name'),
        ];
    }

    public static function getModel(): string
    {
        return Venue::class;
    }

    public function resolveRecord(): ?Model
    {
        return new Venue;
    }

    protected function beforeCreate(): void
    {
        self::$resolvedOwnerId = OwnerContext::resolve()?->getKey();
        self::$wasExplicitGlobal = OwnerContext::isExplicitGlobal();
    }

    public function saveRecord(): void {}

    public static function getCompletedNotificationBody(Import $import): string
    {
        return '';
    }
}

function makeOwnerAwareImport(User $user): Import
{
    $import = new Import;
    $import->user()->associate($user);
    $import->importer = OwnerContextProbeImporter::class;
    $import->total_rows = 1;
    $import->save();

    return $import;
}

it('restores a captured owner context in asynchronous import jobs', function (): void {
    config(['commerce-support.owner.enabled' => true]);
    $owner = User::factory()->create();
    $import = makeOwnerAwareImport($owner);
    $options = OwnerContext::withOwner($owner, fn (): array => OwnerContextOptions::forCurrentOwner());

    OwnerContextProbeImporter::$resolvedOwnerId = null;
    OwnerContextProbeImporter::$wasExplicitGlobal = false;

    OwnerContext::withOwner(null, function () use ($import, $options, $owner): void {
        (new OwnerAwareImportCsv($import, [['name' => 'Probe venue']], ['name' => 'name'], $options))->handle();

        expect(OwnerContextProbeImporter::$resolvedOwnerId)->toBe((string) $owner->getKey())
            ->and(OwnerContextProbeImporter::$wasExplicitGlobal)->toBeFalse()
            ->and(OwnerContext::isExplicitGlobal())->toBeTrue();
    });
});

it('restores explicit global context and fails closed without required owner context', function (): void {
    config(['commerce-support.owner.enabled' => true]);
    $owner = User::factory()->create();
    $import = makeOwnerAwareImport($owner);

    OwnerContextProbeImporter::$resolvedOwnerId = null;
    OwnerContextProbeImporter::$wasExplicitGlobal = false;

    (new OwnerAwareImportCsv($import, [['name' => 'Global venue']], ['name' => 'name'], OwnerContextOptions::explicitGlobal()))->handle();

    expect(OwnerContextProbeImporter::$wasExplicitGlobal)->toBeTrue()
        ->and(OwnerContextProbeImporter::$resolvedOwnerId)->toBeNull();

    expect(fn () => (new OwnerAwareImportCsv($import, [], [], []))->handle())
        ->toThrow(RuntimeException::class);
});

it('wires default Filament import and export actions to owner-aware jobs', function (): void {
    $owner = User::factory()->create();
    $livewire = Mockery::mock(HasTable::class);

    OwnerContext::withOwner($owner, function () use ($livewire): void {
        foreach ([EventSessionResource::class, VenueResource::class] as $resource) {
            $actions = $resource::table(Table::make($livewire))->getHeaderActions();

            $import = collect($actions)->first(static fn ($action): bool => $action instanceof ImportAction);
            $export = collect($actions)->first(static fn ($action): bool => $action instanceof ExportAction);

            expect($import)->toBeInstanceOf(ImportAction::class)
                ->and($import?->getJob())->toBe(OwnerAwareImportCsv::class)
                ->and($export)->toBeInstanceOf(ExportAction::class)
                ->and($export?->getJob())->toBe(OwnerAwarePrepareCsvExport::class);

            $expected = $resource === VenueResource::class
                ? OwnerContextOptions::explicitGlobal()
                : OwnerContextOptions::forCurrentOwner();

            expect($import?->getOptions())->toBe($expected)
                ->and($export?->getOptions())->toBe($expected);
        }
    });

    expect(is_subclass_of(OwnerAwarePrepareCsvExport::class, PrepareCsvExport::class))->toBeTrue()
        ->and(is_subclass_of(OwnerAwareExportCsv::class, ExportCsv::class))->toBeTrue();
});

it('rejects malformed captured owner contexts rather than treating them as uncaptured', function (mixed $context): void {
    expect(fn () => OwnerContextOptions::fromOptions([OwnerContextOptions::KEY => $context]))
        ->toThrow(InvalidArgumentException::class);
})->with([
    [null],
    [[]],
    [['global' => true]],
    [['type' => null, 'id' => null]],
    [['type' => null, 'id' => null, 'global' => 'true']],
    [['type' => null, 'id' => null, 'global' => false]],
]);

it('preserves explicitly captured global event job scope', function (): void {
    expect(OwnerContextOptions::fromOptions(OwnerContextOptions::explicitGlobal())->isExplicitGlobal())->toBeTrue()
        ->and(OwnerContextOptions::fromOptions([])->isExplicitGlobal())->toBeFalse();
});
