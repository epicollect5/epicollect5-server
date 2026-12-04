<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    // Slow log: COUNT(*) by project/form/parent scanned up to ~390k rows (100s+).
    public function up(): void
    {
        $table = config('epicollect.tables.entries');
        if (Schema::hasIndex($table, 'idx_entries_project_form_ref_parent_uuid')) {
            return;
        }
        Schema::table($table, function (Blueprint $table) {
            $table->index(['project_id', 'form_ref', 'parent_uuid'], 'idx_entries_project_form_ref_parent_uuid');
        });
    }

    public function down(): void
    {
        $table = config('epicollect.tables.entries');
        if (!Schema::hasIndex($table, 'idx_entries_project_form_ref_parent_uuid')) {
            return;
        }
        Schema::table($table, function (Blueprint $table) {
            $table->dropIndex('idx_entries_project_form_ref_parent_uuid');
        });
    }
};
