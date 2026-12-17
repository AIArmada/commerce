<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Resources\AffiliateProgramPolicyVersionResource\Pages;

use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Resources\AffiliateProgramPolicyVersionResource;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

final class ListAffiliateProgramPolicyVersions extends ListRecords
{
    protected static string $resource = AffiliateProgramPolicyVersionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createDraft')
                ->authorize(fn (): bool => AffiliateProgramPolicyVersionResource::canCreate())
                ->label('New draft version')
                ->icon('heroicon-o-plus')
                ->schema(AffiliateProgramPolicyVersionResource::draftFormSchema())
                ->action(function (array $data): void {
                    abort_unless(AffiliateProgramPolicyVersionResource::canCreate(), 403);
                    AffiliateProgramPolicyVersionResource::assertTenantProgramAccess((string) $data['program_id']);

                    $terms = [
                        'commission_type' => $data['commission_type'],
                        'commission_value' => (int) $data['commission_value'],
                        'maturity_days' => is_numeric($data['maturity_days'] ?? null) ? (int) $data['maturity_days'] : null,
                        'qualification_event' => $data['qualification_event'] ?: null,
                        'require_acceptance' => (bool) ($data['require_acceptance'] ?? false),
                        'effective_from' => isset($data['effective_from']) ? CarbonImmutable::parse((string) $data['effective_from'])->toIso8601String() : null,
                    ];

                    $terms = array_filter($terms, static fn ($value): bool => $value !== null);

                    app(ProgramPolicyAdministration::class)->createDraft((string) $data['program_id'], $terms);

                    Notification::make()->title('Draft policy version created')->success()->send();
                }),
        ];
    }
}
