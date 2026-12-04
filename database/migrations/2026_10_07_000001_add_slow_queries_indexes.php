<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    // Slow log: child counts by project/form/parent scanned up to ~390k rows.
    // Slow log: api_token auth lookups scanned ~540k users (no index).
    public function up(): void
    {
        // Covers COUNT(*) ... where project_id = ? and form_ref = ? and parent_uuid = ?.
        Schema::table(config('epicollect.tables.entries'), function (Blueprint $table) {
            $table->index(['project_id', 'form_ref', 'parent_uuid'], 'idx_entries_project_form_ref_parent_uuid');
        });
        // Covers where api_token = ? limit 1. Non-unique: empty-string default allows duplicates.
        Schema::table(config('epicollect.tables.users'), function (Blueprint $table) {
            $table->index('api_token', 'idx_users_api_token');
        });
    }

    public function down(): void
    {
        Schema::table(config('epicollect.tables.entries'), function (Blueprint $table) {
            $table->dropIndex('idx_entries_project_form_ref_parent_uuid');
        });
        Schema::table(config('epicollect.tables.users'), function (Blueprint $table) {
            $table->dropIndex('idx_users_api_token');
        });
    }
};
