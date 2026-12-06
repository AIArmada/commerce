<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;

uses(FilamentTestCase::class);

use AIArmada\FilamentTax\Resources\TaxExemptionResource;
use AIArmada\FilamentTax\Resources\TaxExemptionResource\Pages\CreateTaxExemption;
use AIArmada\Tax\Models\TaxClass;
use Filament\Forms\Components\FileUpload;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Component as LivewireComponent;

it('builds tax exemption resource form schema', function (): void {
    $livewire = new class extends LivewireComponent implements HasSchemas
    {
        use InteractsWithSchemas;

        public function render(): string
        {
            return '';
        }
    };

    $schema = TaxExemptionResource::form(Schema::make($livewire));

    expect($schema->getComponents())->not()->toBeEmpty();

    $flatten = function (array $components) use (&$flatten): array {
        $all = [];

        foreach ($components as $component) {
            if (! is_object($component)) {
                continue;
            }

            $all[] = $component;

            if (method_exists($component, 'getChildComponents')) {
                $all = [...$all, ...$flatten($component->getChildComponents())];
            }
        }

        return $all;
    };

    $fileUpload = collect($flatten($schema->getComponents()))
        ->first(function (object $component): bool {
            return ($component instanceof FileUpload)
                && method_exists($component, 'getName')
                && ($component->getName() === 'document_path');
        });

    expect($fileUpload)
        ->toBeInstanceOf(FileUpload::class)
        ->and($fileUpload->getDiskName())->toBe('local')
        ->and($fileUpload->getVisibility())->toBe('private')
        ->and($fileUpload->isOpenable())->toBeFalse()
        ->and($fileUpload->isDownloadable())->toBeFalse();
});

it('exposes the tax exemption administration table and pages', function (): void {
    $table = TaxExemptionResource::table(Table::make(Mockery::mock(HasTable::class)));

    expect(array_keys($table->getColumns()))->toContain('exemptable_id', 'certificate_number', 'taxZone.name', 'status', 'starts_at', 'expires_at')
        ->and(TaxExemptionResource::getPages())->toHaveKeys(['index', 'create', 'view', 'edit']);
});

it('rejects unsupported exemptable entities through the canonical create action', function (): void {
    $page = app(CreateTaxExemption::class);
    $method = new ReflectionMethod($page, 'handleRecordCreation');

    expect(fn () => $method->invoke($page, [
        'exemptable_type' => TaxClass::class,
        'exemptable_id' => 'forged-id',
        'reason' => 'Invalid entity',
    ]))->toThrow(AuthorizationException::class, 'Invalid tax exemption entity.');
});
