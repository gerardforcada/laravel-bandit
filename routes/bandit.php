<?php

use Forcada\Bandit\Http\Controllers\EventController;
use Forcada\Bandit\Http\Controllers\SnapshotController;
use Illuminate\Support\Facades\Route;

Route::prefix(config('bandit.routes.prefix'))->group(function () {
    Route::get('snapshots', SnapshotController::class)->name('bandit.snapshots');

    Route::post('events', EventController::class)
        ->middleware(config('bandit.routes.middleware', []))
        ->name('bandit.events');
});
