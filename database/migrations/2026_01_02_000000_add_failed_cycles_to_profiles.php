<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            // Refresh cycles that ended in failure since the last success. Sets how long the next wait is.
            $table->unsignedInteger('failed_cycles')->default(0)->after('consecutive_failures');
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn('failed_cycles');
        });
    }
};
