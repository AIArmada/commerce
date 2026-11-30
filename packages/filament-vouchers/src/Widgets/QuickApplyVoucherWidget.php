<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Widgets;

use AIArmada\Cart\Features\Snapshots\Models\CartSnapshot as Cart;
use AIArmada\Cart\Runtime\CartInstanceManager;
use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRecordOwnerContext;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\FilamentVouchers\Support\CartSnapshotAccess;
use AIArmada\Vouchers\Exceptions\VoucherException;
use AIArmada\Vouchers\Features\CartIntegration\Api\CartVoucherApplicator;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Validate;
use Throwable;

/**
 * Quick voucher apply widget with inline input field
 *
 * @property-read Schema $form
 */
#[Lazy]
final class QuickApplyVoucherWidget extends Widget implements HasForms
{
    public static function canView(): bool
    {
        return FilamentPermission::hasAbility('voucher.apply') || Gate::getPolicyFor(Cart::class) !== null;
    }

    use InteractsWithForms;
    use VerifiesRecordOwnerContext;

    #[Locked]
    public ?Model $record = null;

    #[Validate('required|string|max:255')]
    public string $voucherCode = '';

    /** @var view-string */
    protected string $view = 'filament-vouchers::widgets.quick-apply-voucher';

    protected int | string | array $columnSpan = 'full';

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TextInput::make('voucherCode')
                    ->label('Voucher Code')
                    ->placeholder('Enter voucher code (e.g., SUMMER2024)')
                    ->required()
                    ->maxLength(255)
                    ->autocomplete(false)
                    ->suffixAction(
                        Action::make('apply')
                            ->label('Apply')
                            ->icon(Heroicon::OutlinedTicket)
                            ->action('applyVoucher')
                    )
                    ->hint('Press Enter or click Apply')
                    ->live(onBlur: false),
            ]);
    }

    public function applyVoucher(): void
    {
        abort_unless($this->record instanceof Cart && CartSnapshotAccess::canApply($this->record), 403);

        $this->validate();

        if (! $this->record instanceof Cart) {
            Notification::make()
                ->warning()
                ->title('Invalid Cart')
                ->body('Cannot apply voucher to this cart.')
                ->send();

            return;
        }

        if (! CartSnapshotAccess::allows($this->record)) {
            Notification::make()
                ->warning()
                ->title('Not Authorized')
                ->body('You cannot modify this cart.')
                ->icon(Heroicon::OutlinedExclamationCircle)
                ->send();

            return;
        }

        $code = mb_trim($this->voucherCode);

        if ($code === '') {
            Notification::make()
                ->warning()
                ->title('Empty Code')
                ->body('Please enter a voucher code.')
                ->send();

            return;
        }

        try {
            $cartInstance = app(CartInstanceManager::class)->resolveForSnapshot($this->record->toSnapshotData());

            app(CartVoucherApplicator::class)->handle($cartInstance, $code);

            Notification::make()
                ->success()
                ->title('Voucher Applied!')
                ->body("Voucher '{$code}' has been applied to this cart.")
                ->icon(Heroicon::OutlinedCheckCircle)
                ->duration(3000)
                ->send();

            // Clear the input
            $this->voucherCode = '';
            $this->form->fill(['voucherCode' => '']);

            // Refresh the page
            $this->dispatch('$refresh');

        } catch (VoucherException $exception) {
            Notification::make()
                ->danger()
                ->title('Cannot Apply Voucher')
                ->body($exception->getMessage())
                ->icon(Heroicon::OutlinedXCircle)
                ->persistent()
                ->send();

            Log::warning('Quick apply voucher failed', [
                'code' => $code,
                'cart_id' => $this->record->id,
                'error' => $exception->getMessage(),
            ]);
        } catch (Throwable $exception) {
            Notification::make()
                ->danger()
                ->title('Error')
                ->body('An unexpected error occurred. Please try again.')
                ->icon(Heroicon::OutlinedXCircle)
                ->send();

            Log::error('Quick apply voucher unexpected error', [
                'code' => $code,
                'cart_id' => $this->record->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
