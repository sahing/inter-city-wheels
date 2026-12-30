<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('abandoned_carts', function (Blueprint $table) {
            $table->id();
            $table->string('cart_token', 80)->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 30)->default('abandoned'); // in_progress, abandoned, contacted, converted, dismissed
            $table->string('service_type', 20)->default('cab'); // cab, bus
            $table->string('trip_type', 30)->nullable(); // oneway, roundtrip, local, airport
            $table->unsignedTinyInteger('current_step')->default(2);
            $table->unsignedTinyInteger('furthest_step')->default(2);
            $table->string('abandonment_stage', 50)->nullable(); // vehicle_selection, checkout_details, login_gate, payment_method, upi_qr, upi_utr, berth_selection
            $table->string('from_city', 150)->nullable();
            $table->string('to_city', 150)->nullable();
            $table->string('route_summary', 255)->nullable();
            $table->string('pickup_location', 255)->nullable();
            $table->string('drop_location', 255)->nullable();
            $table->string('departure_time', 80)->nullable();
            $table->string('return_time', 80)->nullable();
            $table->string('fleet_category', 50)->nullable();
            $table->string('local_package', 60)->nullable();
            $table->integer('distance_km')->nullable();
            $table->decimal('estimated_total', 10, 2)->default(0);
            $table->string('coupon_code', 50)->nullable();
            $table->string('payment_mode', 40)->nullable();
            $table->string('payment_channel', 40)->nullable();
            $table->string('customer_name', 120)->nullable();
            $table->string('customer_phone', 30)->nullable();
            $table->string('customer_email', 150)->nullable();
            $table->json('cart_payload')->nullable();
            $table->text('admin_notes')->nullable();
            $table->foreignId('converted_booking_id')->nullable()->constrained('bookings')->nullOnDelete();
            $table->timestamp('converted_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamp('abandoned_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'last_activity_at']);
            $table->index(['user_id', 'status']);
            $table->index('abandonment_stage');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('abandoned_carts');
    }
};
