<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('guide_seen_at')->nullable();
        });

        Schema::create('ticket_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // 0 is the problem itself, as first reported.
            $table->unsignedBigInteger('message_id')->default(0);
            $table->timestamp('read_at');
            $table->unique(['ticket_id', 'user_id', 'message_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_reads');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['last_seen_at', 'guide_seen_at']);
        });
    }
};
