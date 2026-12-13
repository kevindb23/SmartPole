<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Editor-only: the content size the manual alignment preview assumes when no real item size is known. */
    public function up(): void
    {
        Schema::table('broadcasts', function (Blueprint $t) {
            $t->unsignedInteger('reference_width')->default(1920);
            $t->unsignedInteger('reference_height')->default(1080);
        });
    }

    public function down(): void
    {
        Schema::table('broadcasts', function (Blueprint $t) {
            $t->dropColumn(['reference_width', 'reference_height']);
        });
    }
};
