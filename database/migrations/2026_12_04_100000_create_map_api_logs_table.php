<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('map_api_logs')) {
            Schema::create('map_api_logs', function (Blueprint $table) {
                $table->id();
                $table->string('provider', 32)->index();
                $table->string('engine', 40)->nullable()->index();
                $table->string('operation', 32)->index();
                $table->string('status', 32)->index();
                $table->boolean('is_billable')->default(false)->index();
                $table->boolean('cache_hit')->default(false)->index();
                $table->string('query_summary', 255)->nullable();
                $table->string('endpoint', 255)->nullable();
                $table->unsignedSmallInteger('http_status')->nullable();
                $table->unsignedInteger('latency_ms')->nullable();
                $table->unsignedInteger('distance_km')->nullable();
                $table->unsignedInteger('duration_min')->nullable();
                $table->string('error_message', 500)->nullable();
                $table->json('meta')->nullable();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('ip_address', 45)->nullable();
                $table->timestamps();

                $table->index('created_at');
                $table->index(['provider', 'operation', 'created_at']);
            });
        }

        if (Schema::hasTable('geo_place_cache') && ! Schema::hasColumn('geo_place_cache', 'source_provider')) {
            Schema::table('geo_place_cache', function (Blueprint $table) {
                $table->string('source_provider', 32)->nullable()->after('display_name');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('geo_place_cache') && Schema::hasColumn('geo_place_cache', 'source_provider')) {
            Schema::table('geo_place_cache', function (Blueprint $table) {
                $table->dropColumn('source_provider');
            });
        }

        Schema::dropIfExists('map_api_logs');
    }
};
