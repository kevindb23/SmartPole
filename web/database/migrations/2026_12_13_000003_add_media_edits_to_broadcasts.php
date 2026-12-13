<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Non-destructive edit list for the videos and the box audio of a broadcast. The original files are never changed. */
    public function up(): void
    {
        Schema::table('broadcasts', function (Blueprint $t) {
            $t->json('media_edits')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('broadcasts', function (Blueprint $t) {
            $t->dropColumn('media_edits');
        });
    }
};
