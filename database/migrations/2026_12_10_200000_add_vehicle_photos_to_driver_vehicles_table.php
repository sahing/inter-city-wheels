<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('driver_vehicles', 'vehicle_photos')) {
            Schema::table('driver_vehicles', function (Blueprint $table) {
                $table->json('vehicle_photos')->nullable()->after('features');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('driver_vehicles', 'vehicle_photos')) {
            Schema::table('driver_vehicles', function (Blueprint $table) {
                $table->dropColumn('vehicle_photos');
            });
        }
    }
};
