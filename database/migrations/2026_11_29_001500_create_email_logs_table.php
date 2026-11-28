<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_logs', function (Blueprint $table) {
            $table->id();
            $table->string('event', 80)->index();
            $table->string('event_label', 120)->nullable();
            $table->string('status', 20)->default('sent')->index();
            $table->unsignedBigInteger('recipient_user_id')->nullable()->index();
            $table->string('recipient_name', 120)->nullable();
            $table->string('recipient_email', 160)->nullable()->index();
            $table->string('subject', 255)->nullable();
            $table->text('body_text')->nullable();
            $table->string('mailer', 40)->nullable();
            $table->string('from_address', 160)->nullable();
            $table->string('booking_reference', 60)->nullable()->index();
            $table->text('error_message')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('sent_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_logs');
    }
};
