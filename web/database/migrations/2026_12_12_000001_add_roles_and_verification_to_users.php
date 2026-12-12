<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 16)->default('owner');    // admin | owner | member
            $table->string('source', 16)->default('signup'); // signup | admin | team
            $table->string('verification_code_hash', 64)->nullable();
            $table->timestamp('verification_code_expires_at')->nullable();
            $table->unsignedSmallInteger('verification_attempts')->default(0);
            $table->timestamp('verification_sent_at')->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->index('role');
            $table->index('source');
        });

        // Backfill existing data so that nobody is locked out by the upgrade.
        $now = now();
        DB::table('users')->whereNotNull('parent_id')->update(['role' => 'member', 'source' => 'team']);
        DB::table('users')->whereNull('parent_id')->update(['role' => 'owner', 'source' => 'signup']);
        $first = DB::table('users')->whereNull('parent_id')->orderBy('id')->value('id');
        if ($first !== null) {
            DB::table('users')->where('id', $first)->update(['role' => 'admin', 'source' => 'admin']);
        }
        DB::table('users')->whereNull('email_verified_at')->update(['email_verified_at' => $now]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['role']);
            $table->dropIndex(['source']);
            $table->dropColumn(['role', 'source', 'verification_code_hash', 'verification_code_expires_at',
                'verification_attempts', 'verification_sent_at', 'disabled_at', 'last_login_at']);
        });
    }
};
