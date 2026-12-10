<?php

use App\Http\Controllers\WindowsExplorerController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/speicher/windows-explorer')
    ->name('admin.windows-explorer.')
    ->middleware('throttle:20,1,windows-explorer-setup')
    ->controller(WindowsExplorerController::class)
    ->group(function (): void {
        Route::get('/', 'setup')->name('setup');
        Route::post('/freigeben', 'approve')->name('approve');
        Route::post('/widerrufen', 'revoke')->name('revoke');
        Route::post('/geraete/{device}/widerrufen', 'revokeDevice')->whereUuid('device')->name('revoke-device');
        Route::get('/client', 'package')->name('package');
    });
