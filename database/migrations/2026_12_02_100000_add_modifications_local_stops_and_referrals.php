<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bookings') && ! Schema::hasColumn('bookings', 'local_stops')) {
            Schema::table('bookings', function (Blueprint $table) {
                $table->json('local_stops')->nullable()->after('drop_location');
            });
        }

        if (! Schema::hasTable('booking_modifications')) {
            Schema::create('booking_modifications', function (Blueprint $table) {
                $table->id();
                $table->foreignId('booking_id')->constrained('bookings')->cascadeOnDelete();
                $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('changed_by_name', 120)->nullable();
                $table->string('role', 20)->default('customer');
                $table->string('field_changed', 60);
                $table->text('old_value')->nullable();
                $table->text('new_value')->nullable();
                $table->string('reason', 500)->nullable();
                $table->string('status', 20)->default('approved');
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->string('admin_note', 255)->nullable();
                $table->timestamps();

                $table->index(['booking_id', 'created_at']);
                $table->index(['booking_id', 'status']);
            });
        }

        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table) {
                if (! Schema::hasColumn('users', 'referral_code')) {
                    $table->string('referral_code', 24)->nullable()->unique()->after('firebase_id');
                }
                if (! Schema::hasColumn('users', 'referred_by_user_id')) {
                    $table->foreignId('referred_by_user_id')->nullable()->after('referral_code')
                        ->constrained('users')->nullOnDelete();
                }
            });
        }

        if (! Schema::hasTable('referrals')) {
            Schema::create('referrals', function (Blueprint $table) {
                $table->id();
                $table->foreignId('referrer_user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('referred_user_id')->unique()->constrained('users')->cascadeOnDelete();
                $table->string('referral_code', 24);
                $table->string('status', 20)->default('registered');
                $table->foreignId('qualifying_booking_id')->nullable()->constrained('bookings')->nullOnDelete();
                $table->foreignId('reward_coupon_id')->nullable()->constrained('coupons')->nullOnDelete();
                $table->timestamp('rewarded_at')->nullable();
                $table->timestamps();

                $table->index(['referrer_user_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('referrals');

        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table) {
                if (Schema::hasColumn('users', 'referred_by_user_id')) {
                    $table->dropConstrainedForeignId('referred_by_user_id');
                }
                if (Schema::hasColumn('users', 'referral_code')) {
                    $table->dropUnique(['referral_code']);
                    $table->dropColumn('referral_code');
                }
            });
        }

        Schema::dropIfExists('booking_modifications');

        if (Schema::hasTable('bookings') && Schema::hasColumn('bookings', 'local_stops')) {
            Schema::table('bookings', function (Blueprint $table) {
                $table->dropColumn('local_stops');
            });
        }
    }
};
