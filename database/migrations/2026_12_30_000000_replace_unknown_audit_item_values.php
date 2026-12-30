<?php

use App\Enums\Effectiveness;
use App\Enums\WorkflowStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Audit items saved without a status or effectiveness got the default of the column. That is
     * not a value the application knows, so such an item could not be opened.
     */
    public function up(): void
    {
        DB::table('audit_items')->where('status', 'Not Tested')->update(['status' => WorkflowStatus::NOTSTARTED->value]);
        DB::table('audit_items')->where('effectiveness', 'Unknown')->update(['effectiveness' => Effectiveness::UNKNOWN->value]);
    }

    public function down(): void
    {
        // The old values could not be read, so there is nothing to go back to.
    }
};
