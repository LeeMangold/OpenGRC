<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Give every survey that has an access token a new one, now that the token is kept out of
     * exports. Links in invitations and in the application do not use it.
     */
    public function up(): void
    {
        DB::table('surveys')
            ->select('id')
            ->whereNotNull('access_token')
            ->chunkById(500, function ($surveys): void {
                foreach ($surveys as $survey) {
                    DB::table('surveys')->where('id', $survey->id)->update(['access_token' => Str::random(64)]);
                }
            });
    }

    public function down(): void
    {
        // The previous tokens are not kept.
    }
};
