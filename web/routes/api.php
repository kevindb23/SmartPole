<?php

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
        Route::post('tasks/{id}/ack', [DeviceApiController::class, 'ackTask']);
    });
});
