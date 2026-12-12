<?php

use App\Http\Controllers\Api\GrantController;
use App\Http\Controllers\Telegram\WebhookController;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\VerifyTelegramWebhookSecret;
use Illuminate\Support\Facades\Route;

Route::post('telegram/webhook', WebhookController::class)
    ->middleware(VerifyTelegramWebhookSecret::class)
    ->name('telegram.webhook');

Route::prefix('v1')->middleware([AuthenticateApiToken::class, 'throttle:api-v1'])->group(function () {
    Route::post('grants', [GrantController::class, 'store'])->name('api.grants.store');
    Route::delete('grants/{externalId}', [GrantController::class, 'destroy'])
        ->where('externalId', GrantController::EXTERNAL_ID)
        ->name('api.grants.destroy');
});
