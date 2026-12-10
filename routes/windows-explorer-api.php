<?php

use App\Http\Controllers\WindowsExplorerController;
use Illuminate\Support\Facades\Route;

Route::prefix('windows-explorer/v1')
    ->name('windows-explorer.')
    ->controller(WindowsExplorerController::class)
    ->group(function (): void {
        Route::post('/start', 'start')->middleware('throttle:6,1,windows-explorer-start')->name('start');
        Route::post('/claim', 'claim')->middleware('throttle:30,1,windows-explorer-claim')->name('claim');
        Route::post('/device-challenge', 'challenge')->middleware('throttle:30,1,windows-explorer-challenge')->name('challenge');
        Route::post('/renew', 'renew')->middleware('throttle:30,1,windows-explorer-renew')->name('renew');
        Route::get('/status', 'status')->middleware('throttle:240,1,windows-explorer-status')->name('status');
        Route::post('/disconnect', 'disconnect')->middleware('throttle:30,1,windows-explorer-disconnect')->name('disconnect');
        Route::post('/folders', 'listing')->middleware('throttle:120,1,windows-explorer-folders')->name('folders');
        Route::post('/file', 'file')->middleware('throttle:240,1,windows-explorer-file')->name('file');
    });
