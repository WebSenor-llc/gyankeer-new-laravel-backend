<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** HR: CL = 10 days a year (credited each Jan, lapses 31 Dec). */
return new class extends Migration {
    public function up(): void
    {
        DB::table('leave_types')->where('leave_code', 'CL')->update(['annual_quota' => 10, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('leave_types')->where('leave_code', 'CL')->update(['annual_quota' => 7]);
    }
};
