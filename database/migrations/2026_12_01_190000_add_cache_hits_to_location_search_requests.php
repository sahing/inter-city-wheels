<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('location_search_requests') && ! Schema::hasColumn('location_search_requests', 'cache_hits')) {
            Schema::table('location_search_requests', function (Blueprint $table) {
                $table->unsignedInteger('cache_hits')->default(0)->after('request_count');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('location_search_requests') && Schema::hasColumn('location_search_requests', 'cache_hits')) {
            Schema::table('location_search_requests', function (Blueprint $table) {
                $table->dropColumn('cache_hits');
            });
        }
    }
};
