<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

trait IgnoresCaseLikeMySql
{
    /**
     * MySQL compares text without regard to case. Make this column do the same on SQLite.
     */
    private function ignoreCaseOf(string $table, string $column): void
    {
        if (DB::getDriverName() === 'sqlite') {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->string($column)->collation('nocase')->change());
        }
    }
}
