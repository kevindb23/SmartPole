<?php

use App\Http\Controllers\AppController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BroadcastController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\FileController;
use App\Http\Controllers\PlayerAppController;
use App\Http\Controllers\PlaylistController;
use App\Http\Controllers\RemoteController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\TrackController;
use App\Http\Controllers\SystemUpdateController;
use App\Http\Controllers\UserAdminController;
use App\Http\Controllers\VerificationController;
use Illuminate\Support\Facades\Route;

// Public APK download (no sign-in so TV boxes can fetch it)
Route::get('/player/download', [PlayerAppController::class, 'download'])->name('player.download');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1')->name('login.attempt');
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1')->name('register.store');
});

// Verification link: works without a session (signed id and hash).
Route::get('/email/verify/{id}/{hash}', [VerificationController::class, 'link'])->name('verification.verify');

// Signed-in but possibly unverified: only these routes are reachable until the email is verified.
Route::middleware(['auth', 'active'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/email/verify', [VerificationController::class, 'notice'])->name('verification.notice');
    Route::post('/email/verify', [VerificationController::class, 'submit'])->middleware('throttle:20,1')->name('verification.submit');
    Route::post('/email/resend', [VerificationController::class, 'resend'])->name('verification.resend');
});

Route::middleware(['auth', 'active', 'verified.signage'])->group(function () {
    Route::get('/', fn () => redirect()->route('dashboard'));

    // Users module (platform administrators only)
    Route::middleware('admin')->prefix('users')->name('users.')->group(function () {
        Route::get('/', [UserAdminController::class, 'index'])->name('index');
        Route::get('/create', [UserAdminController::class, 'create'])->name('create');
        Route::post('/', [UserAdminController::class, 'store'])->name('store');
        Route::delete('/', [UserAdminController::class, 'destroyMany'])->name('destroy-many');
        Route::post('/suspend', [UserAdminController::class, 'suspendMany'])->name('suspend-many');
        Route::get('/{user}/edit', [UserAdminController::class, 'edit'])->name('edit');
        Route::put('/{user}', [UserAdminController::class, 'update'])->name('update');
        Route::put('/{user}/limits', [UserAdminController::class, 'limits'])->name('limits');
        Route::post('/{user}/verify', [UserAdminController::class, 'verify'])->name('verify');
        Route::post('/{user}/resend', [UserAdminController::class, 'resend'])->name('resend');
        Route::post('/{user}/suspend', [UserAdminController::class, 'suspend'])->name('suspend');
        Route::post('/{user}/enable', [UserAdminController::class, 'enable'])->name('enable');
        Route::delete('/{user}', [UserAdminController::class, 'destroy'])->name('destroy');
    });
    // System Update module (platform administrators only)
    Route::middleware('admin')->prefix('system-update')->name('system-update.')->group(function () {
        Route::get('/', [SystemUpdateController::class, 'index'])->name('index');
        Route::post('/check', [SystemUpdateController::class, 'check'])->name('check');
        Route::post('/run', [SystemUpdateController::class, 'run'])->name('run');
        Route::post('/cancel', [SystemUpdateController::class, 'cancel'])->name('cancel');
        Route::post('/rollback', [SystemUpdateController::class, 'rollback'])->name('rollback');
        Route::get('/status', [SystemUpdateController::class, 'status'])->name('status');
    });
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Profile (tabs: general, profile, users). Owner-only: virtual users.
    Route::get('/profile', [ProfileController::class, 'show'])->name('profile');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('/profile/password', [ProfileController::class, 'password'])->name('profile.password');
    Route::post('/profile/users', [ProfileController::class, 'storeUser'])->name('profile.users.store');
    Route::put('/profile/users/{user}', [ProfileController::class, 'updateUser'])->name('profile.users.update');
    Route::delete('/profile/users/{user}', [ProfileController::class, 'destroyUser'])->name('profile.users.destroy');

    // Files (drive)
    Route::get('/files', [FileController::class, 'index'])->name('files.index');
    Route::get('/files/picker', [FileController::class, 'picker'])->name('files.picker');            // JSON, used by Add track
    Route::post('/files/upload', [FileController::class, 'upload'])->middleware('perm:files.manage')->name('files.upload'); // JSON, one file per request
    Route::post('/files/folders', [FileController::class, 'storeFolder'])->middleware('perm:files.manage')->name('files.folders.store');
    Route::put('/files/folders/{folder}', [FileController::class, 'updateFolder'])->middleware('perm:files.manage')->name('files.folders.update');
    Route::put('/files/{file}', [FileController::class, 'update'])->middleware('perm:files.manage')->name('files.update'); // rename / move
    Route::delete('/files', [FileController::class, 'destroyMany'])->middleware('perm:files.manage')->name('files.destroy-many'); // ids[], folder_ids[]
    Route::post('/files/{file}/encode', [FileController::class, 'encode'])->middleware('perm:files.manage')->name('files.encode');
    Route::post('/files/{file}/resolution', [FileController::class, 'resolution'])->middleware('perm:files.manage')->name('files.resolution');
    Route::get('/files/queue', [FileController::class, 'queue'])->name('files.queue'); // JSON, encoding queue dialog
Route::get('/files/{file}/download', [FileController::class, 'download'])->name('files.download');
    Route::get('/files/{file}/preview', [FileController::class, 'preview'])->name('files.preview'); // inline, for thumbnails

    // Playlists. {kind} = loopback | advertising
    Route::get('/playlists/{kind}', [PlaylistController::class, 'index'])->where('kind', 'loopback|advertising')->name('playlists.index');
    Route::post('/playlists/{kind}', [PlaylistController::class, 'store'])->where('kind', 'loopback|advertising')->middleware('perm:playlists.manage')->name('playlists.store');
    Route::delete('/playlists', [PlaylistController::class, 'destroyMany'])->middleware('perm:playlists.manage')->name('playlists.destroy-many'); // ids[]
    Route::get('/playlist/{playlist}', [PlaylistController::class, 'show'])->name('playlists.show');
    Route::put('/playlist/{playlist}', [PlaylistController::class, 'update'])->middleware('perm:playlists.manage')->name('playlists.update'); // name, description, mix_tracks
    Route::delete('/playlist/{playlist}', [PlaylistController::class, 'destroy'])->middleware('perm:playlists.manage')->name('playlists.destroy');
    Route::post('/playlist/{playlist}/push', [PlaylistController::class, 'push'])->middleware('perm:playlists.manage')->name('playlists.push'); // "Update playlist on devices"
    Route::get('/playlist/{playlist}/add-track', [TrackController::class, 'create'])->middleware('perm:playlists.manage')->name('tracks.create'); // staging page
    Route::post('/playlist/{playlist}/tracks', [TrackController::class, 'store'])->middleware('perm:playlists.manage')->name('tracks.store'); // items[], position=end|top
    Route::put('/playlist/{playlist}/tracks/{track}', [TrackController::class, 'update'])->middleware('perm:playlists.manage')->name('tracks.update');
    Route::delete('/playlist/{playlist}/tracks', [TrackController::class, 'destroyMany'])->middleware('perm:playlists.manage')->name('tracks.destroy-many'); // ids[]
    Route::post('/playlist/{playlist}/tracks/order', [TrackController::class, 'reorder'])->middleware('perm:playlists.manage')->name('tracks.reorder'); // ids[] in new order

    // Apps (widgets)
    Route::get('/apps', [AppController::class, 'index'])->name('apps.index');
    Route::post('/apps', [AppController::class, 'store'])->middleware('perm:playlists.manage')->name('apps.store');
    Route::get('/apps/{app}', [AppController::class, 'show'])->name('apps.show');
    Route::put('/apps/{app}', [AppController::class, 'update'])->middleware('perm:playlists.manage')->name('apps.update');
    Route::delete('/apps/{app}', [AppController::class, 'destroy'])->middleware('perm:playlists.manage')->name('apps.destroy');
    Route::post('/apps/{app}/playlist', [AppController::class, 'createPlaylist'])->middleware('perm:playlists.manage')->name('apps.playlist');

    // Devices
    Route::middleware('perm:devices.view')->group(function () {
        Route::get('/devices', [DeviceController::class, 'index'])->name('devices.index');
        Route::get('/devices/poll', [DeviceController::class, 'poll'])->name('devices.poll'); // JSON, live table refresh
        Route::get('/devices/activate/check', [DeviceController::class, 'activateCheck'])->name('devices.activate.check'); // JSON ?duid=
        Route::get('/devices/{device}', [DeviceController::class, 'show'])->name('devices.show'); // tabs: device, tasks, manage
        Route::get('/devices/{device}/commands/{command}/file', [DeviceController::class, 'commandFile'])->name('devices.commands.file');
    });
    Route::middleware('perm:devices.manage')->group(function () {
        Route::post('/devices/activate', [DeviceController::class, 'activate'])->middleware('throttle:device-activate')->name('devices.activate'); // JSON: duid, name
        Route::delete('/devices', [DeviceController::class, 'destroyMany'])->name('devices.destroy-many');
        Route::put('/devices/settings', [DeviceController::class, 'updateAllSettings'])->name('devices.settings.all');
        Route::put('/devices/{device}', [DeviceController::class, 'update'])->name('devices.update'); // name + settings
        Route::delete('/devices/{device}', [DeviceController::class, 'destroy'])->name('devices.destroy'); // deactivate
        Route::post('/devices/{device}/commands', [DeviceController::class, 'command'])->name('devices.command'); // type
    });

    // Remote: status, latest snapshot and commands for each screen
    Route::middleware('perm:devices.view')->group(function () {
        Route::get('/remote', [RemoteController::class, 'index'])->name('remote.index');
        Route::get('/remote/devices/{device}/snapshot', [RemoteController::class, 'snapshot'])->name('remote.snapshot');
    });
    Route::post('/remote/devices/{device}/commands', [RemoteController::class, 'command'])->middleware('perm:devices.manage')->name('remote.command');

    // Player app (APK) page
    Route::get('/player', [PlayerAppController::class, 'show'])->name('player.show');
    Route::post('/player/fetch', [PlayerAppController::class, 'fetch'])->middleware('admin')->name('player.fetch');

    // Broadcasts
    Route::get('/broadcasts', [BroadcastController::class, 'index'])->name('broadcasts.index');
    Route::post('/broadcasts', [BroadcastController::class, 'store'])->middleware('perm:broadcasts.manage')->name('broadcasts.store'); // name, description, devices=all|none
    Route::post('/broadcasts/update-all', [BroadcastController::class, 'updateAll'])->middleware('perm:broadcasts.manage')->name('broadcasts.update-all');
    Route::delete('/broadcasts', [BroadcastController::class, 'destroyMany'])->middleware('perm:broadcasts.manage')->name('broadcasts.destroy-many'); // ids[]
    Route::get('/broadcasts/{broadcast}', [BroadcastController::class, 'show'])->name('broadcasts.show'); // tabs: status, content, properties, devices, history
    Route::put('/broadcasts/{broadcast}', [BroadcastController::class, 'update'])->middleware('perm:broadcasts.manage')->name('broadcasts.update'); // name, description, schedule
    Route::delete('/broadcasts/{broadcast}', [BroadcastController::class, 'destroy'])->middleware('perm:broadcasts.manage')->name('broadcasts.destroy');
    Route::put('/broadcasts/{broadcast}/layout', [BroadcastController::class, 'layout'])->middleware('perm:broadcasts.manage')->name('broadcasts.layout');
    Route::put('/broadcasts/{broadcast}/screen', [BroadcastController::class, 'screen'])->middleware('perm:broadcasts.manage')->name('broadcasts.screen'); // layout editor: JSON
    Route::put('/broadcasts/{broadcast}/media-edits', [BroadcastController::class, 'mediaEdits'])->middleware('perm:broadcasts.manage')->name('broadcasts.media-edits'); // video and audio edit list: JSON
    Route::put('/broadcasts/{broadcast}/zones', [BroadcastController::class, 'zones'])->middleware('perm:broadcasts.manage')->name('broadcasts.zones'); // zones[i][] playlist ids
    Route::put('/broadcasts/{broadcast}/devices', [BroadcastController::class, 'devices'])->middleware('perm:broadcasts.manage')->name('broadcasts.devices'); // device_ids[]
    Route::post('/broadcasts/{broadcast}/play', [BroadcastController::class, 'play'])->middleware('perm:broadcasts.manage')->name('broadcasts.play');
    Route::post('/broadcasts/{broadcast}/stop', [BroadcastController::class, 'stop'])->middleware('perm:broadcasts.manage')->name('broadcasts.stop');
    Route::post('/broadcasts/{broadcast}/update', [BroadcastController::class, 'push'])->middleware('perm:broadcasts.manage')->name('broadcasts.push');
});
