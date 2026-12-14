<?php

use App\Http\Controllers\Api\DeviceAccountController;
use App\Http\Controllers\Api\DeviceApiController;
use Illuminate\Support\Facades\Route;

// Served under /api. Device protocol, JSON, bearer token. See docs/DEVICE_API.md
Route::prefix('device')->group(function () {
    Route::post('register', [DeviceApiController::class, 'register'])->middleware('throttle:device-register');

    Route::middleware(['device', 'throttle:device-api'])->group(function () {
        Route::get('status', [DeviceApiController::class, 'status']);
        Route::post('heartbeat', [DeviceApiController::class, 'heartbeat']);
        Route::get('manifest', [DeviceApiController::class, 'manifest']);
        Route::get('media/{uuid}', [DeviceApiController::class, 'media']);
        Route::post('commands/{id}/ack', [DeviceApiController::class, 'ackCommand']);
        Route::post('snapshot', [DeviceApiController::class, 'snapshot']);
        Route::post('tasks/{id}/ack', [DeviceApiController::class, 'ackTask']);

        // Account sign-up and sign-in from the player (the device may still be unactivated). See docs/DEVICE_API.md
        Route::prefix('account')->group(function () {
            Route::post('register', [DeviceAccountController::class, 'register'])->middleware('throttle:device-account-register');
            Route::post('verify', [DeviceAccountController::class, 'verify'])->middleware('throttle:device-account-verify');
            Route::post('resend', [DeviceAccountController::class, 'resend'])->middleware('throttle:device-account-resend');
            Route::post('login', [DeviceAccountController::class, 'login'])->middleware('throttle:device-account-login');
        });
    });
});
