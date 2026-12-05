<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('geo_route_cache') && ! Schema::hasColumn('geo_route_cache', 'route_geometry')) {
            Schema::table('geo_route_cache', function (Blueprint $table) {
                $table->longText('route_geometry')->nullable()->after('engine');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('geo_route_cache') && Schema::hasColumn('geo_route_cache', 'route_geometry')) {
            Schema::table('geo_route_cache', function (Blueprint $table) {
                $table->dropColumn('route_geometry');
            });
        }
    }
};
