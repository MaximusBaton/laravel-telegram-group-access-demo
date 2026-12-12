<?php

use App\Http\Controllers\SimulatorController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'home')->name('home');

// The simulator exists only with the fake driver: with a real bot these routes are not registered.
if (config('telegram.driver') === 'fake') {
    Route::prefix('simulator')->name('simulator.')->controller(SimulatorController::class)->group(function () {
        Route::get('/', 'show')->name('show');
        Route::get('state', 'state')->name('state');
        Route::post('message', 'message')->name('message');
        Route::post('open-link', 'openLink')->name('open-link');
        Route::post('leave', 'leave')->name('leave');
        Route::post('block', 'block')->name('block');
        Route::post('fast-forward', 'fastForward')->name('fast-forward');
        Route::post('reset', 'reset')->name('reset');
    });
}
