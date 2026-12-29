<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor_users', function (Blueprint $table) {
            $table->unsignedInteger('magic_login_version')->default(0); // Goes up when a sign-in link is used
        });
    }

    public function down(): void
    {
        Schema::table('vendor_users', function (Blueprint $table) {
            $table->dropColumn('magic_login_version');
        });
    }
};
