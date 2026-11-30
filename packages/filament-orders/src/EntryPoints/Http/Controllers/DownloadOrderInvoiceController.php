<?php

declare(strict_types=1);

namespace AIArmada\FilamentOrders\EntryPoints\Http\Controllers;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Runtime\OrderInvoiceDownload;
use Filament\Facades\Filament;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

final readonly class DownloadOrderInvoiceController
{
    public function __invoke(string $order): Responsable | Response
    {
        if (OwnerScopeConfigFactory::fromConfig('orders.owner')->enabled && OwnerContext::resolve() === null && ! OwnerContext::isExplicitGlobal()) {
            abort(404);
        }

        $record = Order::query()
            ->forOwner(includeGlobal: OwnerScopeConfigFactory::fromConfig('orders.owner')->includeGlobal)
            ->findOrFail($order);

        $user = Filament::auth()->user();

        abort_unless($user && Gate::forUser($user)->allows('view', $record), 403);

        return app(OrderInvoiceDownload::class)->download((string) $record->getKey());
    }
}
