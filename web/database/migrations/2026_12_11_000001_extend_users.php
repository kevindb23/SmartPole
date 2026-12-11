<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Virtual users: a sub-account points at its owner via parent_id.
            $table->foreignId('parent_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('company')->nullable();
            $table->string('timezone')->default('UTC');
            $table->json('permissions')->nullable(); // list of permission keys, sub-accounts only
            $table->unsignedBigInteger('quota_bytes')->default(1073741824); // owner accounts only
            $table->unsignedInteger('device_limit')->default(10);           // owner accounts only
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_id');
            $table->dropColumn(['company', 'timezone', 'permissions', 'quota_bytes', 'device_limit']);
        });
    }
};
