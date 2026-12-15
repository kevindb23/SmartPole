<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Rotation of each box of a preset layout, keyed by zone index (0, 90, 180 or 270 degrees). Custom boxes keep theirs in custom_zones. */
    public function up(): void
    {
        Schema::table('broadcasts', function (Blueprint $t) {
            $t->json('preset_rotations')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('broadcasts', function (Blueprint $t) {
            $t->dropColumn('preset_rotations');
        });
    }
};
