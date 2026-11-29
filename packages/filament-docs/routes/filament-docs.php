<?php

declare(strict_types=1);

use AIArmada\Docs\EntryPoints\Http\Controllers\DocDownloadController;
use AIArmada\Docs\EntryPoints\Http\Controllers\DocPreviewController;
use AIArmada\FilamentDocs\EntryPoints\Http\Middleware\AuthorizeDocumentView;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', AuthorizeDocumentView::class])
    ->prefix('filament-docs')
    ->name('filament-docs.')
    ->group(function (): void {
        Route::get('/documents/{doc}/view', DocPreviewController::class)
            ->name('documents.view');

        Route::get('/download/{doc}', DocDownloadController::class)
            ->name('download');
    });
