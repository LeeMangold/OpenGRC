<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Registration used to mark any address a visitor typed in as confirmed. A
 * confirmed address now gives access to the surveys sent to it, so existing
 * accounts have to confirm theirs by signing in through a survey's link.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('vendor_users')
            ->whereNotNull('email_verified_at')
            ->update(['email_verified_at' => null]);
    }

    public function down(): void
    {
        // The old values proved nothing, so there is nothing to restore
    }
};
