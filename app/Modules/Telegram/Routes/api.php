<?php

use App\Modules\Telegram\Http\Controllers\TelegramWebhookController;
use Illuminate\Support\Facades\Route;

Route::middleware('api')->post('/api/v1/telegram/webhook', TelegramWebhookController::class)
    ->name('api.v1.telegram.webhook');
