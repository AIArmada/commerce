<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Pages;

use AIArmada\Affiliates\Authorization\AffiliatePermission;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimAccess;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimAction;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimDeadlines;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimRecord;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaims;
use AIArmada\CommerceSupport\Authorization\FilamentGate;
use BackedEnum;
use Filament\Pages\Page;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use UnitEnum;

final class ConversionEvidenceReviewPage extends Page
{
    public string $scopeReference = '';

    #[Locked]
    public ?string $activeScope = null;

    #[Locked]
    public ?string $cursor = null;

    #[Locked]
    public ?string $claimId = null;

    #[Locked]
    public ?int $expectedVersion = null;

    #[Locked]
    public ?string $actionReference = null;

    public string $reviewAction = '';

    public string $evidenceReference = '';

    public string $reasonCode = '';

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-document-magnifying-glass';

    protected static ?string $navigationLabel = 'Conversion Evidence Review';

    /** @var view-string */
    protected string $view = 'filament-affiliates::pages.conversion-evidence-review';

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-affiliates.navigation.group');
    }

    public static function canAccess(): bool
    {
        return app()->bound(ConversionEvidenceClaimAccess::class)
            && app()->bound(ConversionEvidenceClaimDeadlines::class)
            && FilamentGate::allows(AffiliatePermission::ReviewEvidence);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function loadScope(): void
    {
        abort_unless(static::canAccess(), 403);

        try {
            app(ConversionEvidenceClaims::class)->listForScope($this->scopeReference, limit: 1);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['scopeReference' => $exception->getMessage()]);
        }

        $this->activeScope = $this->scopeReference;
        $this->cursor = null;
        $this->clearSelection();
    }

    public function firstPage(): void
    {
        abort_unless(static::canAccess() && $this->activeScope !== null, 403);

        app(ConversionEvidenceClaims::class)->listForScope($this->activeScope, limit: 1);
        $this->cursor = null;
        $this->clearSelection();
    }

    public function nextPage(string $afterId): void
    {
        abort_unless(static::canAccess() && $this->activeScope !== null, 403);

        app(ConversionEvidenceClaims::class)->listForScope($this->activeScope, $afterId, 1);
        $this->cursor = $afterId;
        $this->clearSelection();
    }

    private function clearSelection(): void
    {
        $this->claimId = null;
        $this->expectedVersion = null;
        $this->actionReference = null;
        $this->reviewAction = '';
        $this->evidenceReference = '';
        $this->reasonCode = '';
        $this->resetValidation();
    }

    public function selectClaim(string $claimId): void
    {
        abort_unless(static::canAccess() && $this->activeScope !== null, 403);
        abort_unless(Str::isUuid($claimId), 404);

        $claim = app(ConversionEvidenceClaims::class)->read($this->activeScope, $claimId);
        $this->claimId = $claim->id;
        $this->expectedVersion = $claim->version;
        $this->actionReference = (string) Str::uuid();
        $this->reviewAction = '';
        $this->evidenceReference = '';
        $this->reasonCode = '';
    }

    public function applyReview(): void
    {
        abort_unless(static::canAccess() && $this->activeScope !== null && $this->claimId !== null && $this->expectedVersion !== null && $this->actionReference !== null, 403);

        $action = ConversionEvidenceClaimAction::tryFrom($this->reviewAction);
        if ($action === null || ! in_array($action, [
            ConversionEvidenceClaimAction::MerchantConfirm,
            ConversionEvidenceClaimAction::MerchantDispute,
            ConversionEvidenceClaimAction::RequestEvidence,
            ConversionEvidenceClaimAction::Corroborate,
            ConversionEvidenceClaimAction::Reject,
        ], true)) {
            throw ValidationException::withMessages(['reviewAction' => 'Select an authorized review action.']);
        }

        try {
            $deadline = in_array($action, [ConversionEvidenceClaimAction::Corroborate, ConversionEvidenceClaimAction::Reject], true)
                ? app(ConversionEvidenceClaimDeadlines::class)->appealDeadline($this->activeScope, $this->claimId, $this->actionReference)
                : null;

            app(ConversionEvidenceClaims::class)->transition(
                $this->activeScope,
                $this->claimId,
                $action,
                $this->actionReference,
                $this->expectedVersion,
                $this->evidenceReference === '' ? null : $this->evidenceReference,
                $this->reasonCode === '' ? null : $this->reasonCode,
                $deadline,
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['reviewAction' => $exception->getMessage()]);
        }

        $this->selectClaim($this->claimId);
    }

    /** @return array{claims: list<ConversionEvidenceClaimRecord>, history: list<ConversionEvidenceClaimRecord>} */
    public function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);

        if ($this->activeScope === null) {
            return ['claims' => [], 'history' => []];
        }

        $claims = app(ConversionEvidenceClaims::class);

        return [
            'claims' => $claims->listForScope($this->activeScope, $this->cursor),
            'history' => $this->claimId === null ? [] : $claims->history($this->activeScope, $this->claimId),
        ];
    }
}
