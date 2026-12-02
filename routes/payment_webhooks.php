<?php

// Loaded from routes/web.php under the web stack, so every path added here must also
// be listed in the CSRF exception list in bootstrap/app.php; without it the provider's
// unauthenticated POST is rejected with 419.

use App\Http\Controllers\Billing\ClickWebhookController;
use App\Http\Controllers\Billing\LemonSqueezyWebhookController;
use App\Http\Controllers\Billing\PaynetWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/payments/click/webhook', ClickWebhookController::class)
    ->middleware('throttle:billing.webhook')
    ->name('payments.click.webhook');

Route::post('/click_webhook.php', ClickWebhookController::class)
    ->middleware('throttle:billing.webhook')
    ->name('payments.click.webhook.legacy');

Route::post('/payments/click/advanced_shop.php', ClickWebhookController::class)
    ->middleware('throttle:billing.webhook')
    ->name('payments.click.webhook.advanced');

Route::post('/payments/click/advenced_shop.php', ClickWebhookController::class)
    ->middleware('throttle:billing.webhook')
    ->name('payments.click.webhook.advenced');

Route::post('/payments/paynet/webhook', PaynetWebhookController::class)
    ->middleware('throttle:billing.webhook')
    ->name('payments.paynet.webhook');

Route::post('/paynet_webhook.php', PaynetWebhookController::class)
    ->middleware('throttle:billing.webhook')
    ->name('payments.paynet.webhook.legacy');

Route::post('/payments/lemon-squeezy/webhook', LemonSqueezyWebhookController::class)
    ->middleware('throttle:billing.webhook')
    ->name('payments.lemon_squeezy.webhook');
