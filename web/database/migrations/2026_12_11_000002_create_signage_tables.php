<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // account_id always points at the OWNER user (sub-accounts share the owner's data).
        Schema::create('folders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('parent_id')->nullable()->constrained('folders')->cascadeOnDelete();
            $t->string('name');
            $t->timestamps();
        });

        Schema::create('files', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('account_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('folder_id')->nullable()->constrained('folders')->nullOnDelete();
            $t->string('name');                    // display name
            $t->string('kind', 12);                // video | audio | image | web
            $t->string('mime')->nullable();
            $t->string('extension', 10)->nullable();
            $t->string('path');                    // relative to storage disk "media"
            $t->unsignedBigInteger('size')->default(0);
            $t->string('sha256', 64)->nullable();
            $t->integer('duration_sec')->nullable(); // null for image/unknown
            $t->timestamps();
        });

        Schema::create('apps', function (Blueprint $t) { // widgets
            $t->id();
            $t->foreignId('account_id')->constrained('users')->cascadeOnDelete();
            $t->string('name');
            $t->string('type', 30); // scrolling_text|clock|compact_clock|weather|compact_weather|digital_board
            $t->json('config')->nullable();
            $t->timestamps();
        });

        Schema::create('playlists', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('users')->cascadeOnDelete();
            $t->string('name');
            $t->text('description')->nullable();
            $t->string('kind', 12); // loopback | advertising
            $t->boolean('mix_tracks')->default(false);
            $t->unsignedInteger('version')->default(1); // bumped on every content/property change
            $t->timestamps();
        });

        Schema::create('playlist_tracks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('playlist_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('position')->default(0);
            $t->string('source', 10);              // file | url | widget
            $t->foreignId('file_id')->nullable()->constrained('files')->cascadeOnDelete();
            $t->foreignId('app_id')->nullable()->constrained('apps')->cascadeOnDelete();
            $t->string('name');
            $t->string('url', 2048)->nullable();
            $t->string('url_type', 10)->nullable(); // video|audio|picture|web|youtube
            $t->unsignedInteger('duration_sec')->nullable(); // how long images/web/widgets show
            // track properties
            $t->boolean('resume_after_interrupt')->default(false);
            $t->boolean('mute_other_zones')->default(false);
            $t->unsignedInteger('interval_min')->nullable(); // advertising: play every N minutes
            $t->date('date_from')->nullable();
            $t->date('date_to')->nullable();
            $t->time('time_from')->nullable();
            $t->time('time_to')->nullable();
            $t->unsignedTinyInteger('weekdays')->default(127); // bit0=Mon ... bit6=Sun
            $t->timestamps();
        });

        Schema::create('devices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('name')->nullable();
            $t->string('duid', 6)->unique();        // pairing code shown on the TV
            $t->timestamp('duid_expires_at')->nullable(); // only while unactivated
            $t->string('token_hash', 64)->unique(); // sha256 of the bearer token
            $t->timestamp('activated_at')->nullable();
            $t->timestamp('last_seen_at')->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('android_version', 30)->nullable();
            $t->string('app_version', 30)->nullable();
            $t->unsignedBigInteger('storage_free_bytes')->nullable();
            $t->unsignedTinyInteger('download_percent')->default(0);
            $t->string('state', 20)->default('idle'); // idle|waiting_to_play|downloading|ready_to_play|playing|error
            $t->string('now_playing')->nullable();
            $t->unsignedInteger('applied_version')->default(0); // manifest version the device has applied
            $t->json('settings')->nullable(); // start_on_boot, auto_restart, max_volume, brightness, legacy_player
            $t->timestamps();
        });

        Schema::create('device_commands', function (Blueprint $t) {
            $t->id();
            $t->foreignId('device_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('type', 20);    // screenshot|log|reset_broadcast|restart|refresh|clear_cache
            $t->string('status', 12)->default('new'); // new|sent|successful|failed
            $t->text('result')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });

        Schema::create('broadcasts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('users')->cascadeOnDelete();
            $t->string('name');
            $t->text('description')->nullable();
            $t->string('status', 10)->default('stopped'); // stopped | playing
            $t->string('layout', 30)->default('full');    // key from config/signage.php layouts
            $t->unsignedInteger('version')->default(1);
            $t->string('timezone')->default('UTC');
            $t->date('date_from')->nullable();
            $t->date('date_to')->nullable();
            $t->time('time_from')->nullable();
            $t->time('time_to')->nullable();
            $t->unsignedTinyInteger('weekdays')->default(127);
            $t->timestamps();
        });

        Schema::create('broadcast_zone_playlists', function (Blueprint $t) {
            $t->id();
            $t->foreignId('broadcast_id')->constrained()->cascadeOnDelete();
            $t->unsignedTinyInteger('zone');          // index into the layout's zones
            $t->foreignId('playlist_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('position')->default(0);
            $t->unique(['broadcast_id', 'zone', 'playlist_id']);
        });

        Schema::create('broadcast_device', function (Blueprint $t) {
            $t->foreignId('broadcast_id')->constrained()->cascadeOnDelete();
            $t->foreignId('device_id')->constrained()->cascadeOnDelete();
            $t->unique('device_id'); // a device belongs to at most one broadcast
            $t->primary(['broadcast_id', 'device_id']);
        });

        Schema::create('device_tasks', function (Blueprint $t) { // task history
            $t->id();
            $t->foreignId('device_id')->constrained()->cascadeOnDelete();
            $t->foreignId('broadcast_id')->nullable()->constrained()->nullOnDelete();
            $t->string('broadcast_name')->nullable(); // kept if the broadcast is deleted
            $t->string('action', 10);  // play | stop | update | remove
            $t->string('status', 12)->default('queued'); // queued|sent|successful|failed|superseded
            $t->string('message')->nullable();
            $t->unsignedInteger('version')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['device_tasks', 'broadcast_device', 'broadcast_zone_playlists', 'broadcasts', 'device_commands', 'devices', 'playlist_tracks', 'playlists', 'apps', 'files', 'folders'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
