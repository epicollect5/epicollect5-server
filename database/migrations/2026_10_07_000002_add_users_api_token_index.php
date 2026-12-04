<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    // Slow log: api_token auth lookups scanned ~540k users (no index).
    public function up(): void
    {
        $table = config('epicollect.tables.users');
        if (Schema::hasIndex($table, 'idx_users_api_token')) {
            return;
        }
        // Non-unique: empty-string default allows duplicates.
        Schema::table($table, function (Blueprint $table) {
            $table->index('api_token', 'idx_users_api_token');
        });
    }

    public function down(): void
    {
        $table = config('epicollect.tables.users');
        if (!Schema::hasIndex($table, 'idx_users_api_token')) {
            return;
        }
        Schema::table($table, function (Blueprint $table) {
            $table->dropIndex('idx_users_api_token');
        });
    }
};
