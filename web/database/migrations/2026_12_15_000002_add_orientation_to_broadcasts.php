<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Screen orientation of a broadcast: landscape (default) or portrait. The player turns to match. */
    public function up(): void
    {
        Schema::table('broadcasts', function (Blueprint $t) {
            $t->string('orientation', 12)->default('landscape');
        });
    }

    public function down(): void
    {
        Schema::table('broadcasts', function (Blueprint $t) {
            $t->dropColumn('orientation');
        });
    }
};
