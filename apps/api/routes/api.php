<?php

use App\Http\Controllers\Api\V1\CartController;
use App\Http\Controllers\Api\V1\CheckoutController;
use App\Http\Controllers\Api\V1\MpesaCallbackController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {

    // M-Pesa callback endpoint.
    // External provider requests do not use Sanctum.
    Route::post(
        '/payments/mpesa/callback/{token}',
        MpesaCallbackController::class
    )
        ->where('token', '[a-f0-9]{64}')
        ->middleware('throttle:mpesa-callbacks')
        ->name('payments.mpesa.callback');

    // Authenticated customer endpoints.
    Route::middleware('auth:sanctum')
        ->group(function () {

            Route::get('/cart', [
                CartController::class,
                'show',
            ]);

            Route::post('/cart/items', [
                CartController::class,
                'store',
            ]);

            Route::patch('/cart/items/{cartItem}', [
                CartController::class,
                'update',
            ]);

            Route::delete('/cart/items/{cartItem}', [
                CartController::class,
                'destroy',
            ]);

            Route::post('/checkout', [
                CheckoutController::class,
                'store',
            ]);
        });
});
