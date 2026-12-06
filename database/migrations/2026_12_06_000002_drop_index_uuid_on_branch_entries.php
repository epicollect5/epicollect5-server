<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    // Production-only, non-unique duplicate of the unique `uuid` index; never created by a migration.
    public function up(): void
    {
        $table = config('epicollect.tables.branch_entries');
        if (!Schema::hasIndex($table, 'index_uuid')) {
            return;
        }
        Schema::table($table, function (Blueprint $table) {
            $table->dropIndex('index_uuid');
        });
    }

    public function down(): void
    {
        $table = config('epicollect.tables.branch_entries');
        if (Schema::hasIndex($table, 'index_uuid')) {
            return;
        }
        Schema::table($table, function (Blueprint $table) {
            $table->index(['uuid'], 'index_uuid');
        });
    }
};
