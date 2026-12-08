<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One per browser or phone that asked for alerts.
        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('endpoint');
            // Endpoints are too long to index.
            $table->char('endpoint_hash', 64)->unique();
            $table->timestamps();
        });

        Schema::create('ai_notes', function (Blueprint $table) {
            $table->id();
            $table->morphs('subject');
            $table->string('state', 20);
            $table->json('result')->nullable();
            $table->string('error')->nullable();
            $table->foreignId('requested_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_notes');
        Schema::dropIfExists('push_subscriptions');
    }
};
