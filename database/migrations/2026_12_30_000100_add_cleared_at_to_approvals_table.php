<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An approval stops counting when the checklist is changed, but stays on record.
     */
    public function up(): void
    {
        Schema::table('approvals', function (Blueprint $table) {
            $table->timestamp('cleared_at')->nullable()->after('approved_at');
        });
    }

    /**
     * Without the column every approval counts, so the cleared ones cannot stay.
     */
    public function down(): void
    {
        DB::table('approvals')->whereNotNull('cleared_at')->delete();

        Schema::table('approvals', function (Blueprint $table) {
            $table->dropColumn('cleared_at');
        });
    }
};
