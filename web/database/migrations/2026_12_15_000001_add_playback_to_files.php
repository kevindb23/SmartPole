<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Videos get a player copy: the original stays in `path`, the encoded copy (or the original, when it already
     * matches the safe profile) is `playback_path`. Players only ever receive a video whose status is ready.
     * Videos uploaded before this change are marked pending and encoded by `php artisan signage:encode-pending`.
     */
    public function up(): void
    {
        Schema::table('files', function (Blueprint $table) {
            $table->string('playback_status', 16)->nullable()->after('duration_sec');
            $table->string('playback_path')->nullable();
            $table->unsignedBigInteger('playback_size')->nullable();
            $table->string('playback_sha256', 64)->nullable();
            $table->string('playback_error', 500)->nullable();
        });

        DB::table('files')->where('kind', 'video')->update(['playback_status' => 'pending']);
    }

    public function down(): void
    {
        Schema::table('files', function (Blueprint $table) {
            $table->dropColumn(['playback_status', 'playback_path', 'playback_size', 'playback_sha256', 'playback_error']);
        });
    }
};
