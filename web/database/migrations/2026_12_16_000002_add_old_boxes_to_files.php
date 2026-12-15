<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * player_legacy_level: the "Old boxes (compatibility)" choice for a video's player copy (H.264 level 2.1).
     * playback_legacy_level: whether the copy players get was encoded that way.
     */
    public function up(): void
    {
        Schema::table('files', function (Blueprint $table) {
            $table->boolean('player_legacy_level')->default(false)->after('playback_height');
            $table->boolean('playback_legacy_level')->default(false)->after('player_legacy_level');
        });
    }

    public function down(): void
    {
        Schema::table('files', function (Blueprint $table) {
            $table->dropColumn(['player_legacy_level', 'playback_legacy_level']);
        });
    }
};
