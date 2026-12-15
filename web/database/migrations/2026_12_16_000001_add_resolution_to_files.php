<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * player_max_height: the resolution chosen for a video's player copy (1080 = original up to 1080p, 720, 480, 360),
     * or null to use the default from SIGNAGE_VIDEO_DEFAULT_HEIGHT. playback_height: the height of the copy players get.
     */
    public function up(): void
    {
        Schema::table('files', function (Blueprint $table) {
            $table->unsignedSmallInteger('player_max_height')->nullable()->after('playback_error');
            $table->unsignedSmallInteger('playback_height')->nullable()->after('player_max_height');
        });
    }

    public function down(): void
    {
        Schema::table('files', function (Blueprint $table) {
            $table->dropColumn(['player_max_height', 'playback_height']);
        });
    }
};
