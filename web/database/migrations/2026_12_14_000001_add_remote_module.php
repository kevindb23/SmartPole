<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $t) {
            $t->timestamp('snapshot_at')->nullable();      // last snapshot of the player's own view (device-snapshots/{id}.jpg)
        });
        Schema::table('device_commands', function (Blueprint $t) {
            $t->string('payload', 200)->nullable();        // text for the "message" command
        });
    }

    public function down(): void
    {
        Schema::table('devices', fn (Blueprint $t) => $t->dropColumn('snapshot_at'));
        Schema::table('device_commands', fn (Blueprint $t) => $t->dropColumn('payload'));
    }
};
