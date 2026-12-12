<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('broadcasts', function (Blueprint $t) {
            $t->string('layout_mode', 10)->default('preset');     // preset | custom
            $t->string('screen_preset', 20)->default('1920x1080'); // key of config('signage.screen_presets') or custom
            $t->unsignedInteger('screen_width')->default(1920);
            $t->unsignedInteger('screen_height')->default(1080);
            $t->json('custom_zones')->nullable();                   // [{id,name,x,y,w,h,z,fit}] percentages of the screen
            $t->unsignedSmallInteger('focus_zone')->nullable();     // zone id (preset: index, custom: custom zone id)
            $t->string('focus_mode', 10)->default('none');          // none | fit | center
        });
    }

    public function down(): void
    {
        Schema::table('broadcasts', function (Blueprint $t) {
            $t->dropColumn(['layout_mode', 'screen_preset', 'screen_width', 'screen_height', 'custom_zones', 'focus_zone', 'focus_mode']);
        });
    }
};
