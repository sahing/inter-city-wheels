<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('location_search_requests', function (Blueprint $table) {
            $table->id();
            $table->string('query_key', 64)->unique();
            $table->string('query', 120);
            $table->string('status', 20)->default('unresolved');
            $table->unsignedInteger('search_count')->default(0);
            $table->unsignedInteger('request_count')->default(0);
            $table->unsignedInteger('cache_hits')->default(0);
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_geocode_attempt_at')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('service_location_id')->nullable();
            $table->timestamps();

            $table->index(['status', 'last_seen_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('location_search_requests');
    }
};
