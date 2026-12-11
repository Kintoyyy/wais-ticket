<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_messages', function (Blueprint $table): void {
            $table->foreignId('reply_to_id')->nullable()->after('user_id')->constrained('ticket_messages')->nullOnDelete();
            $table->json('mentions')->nullable()->after('body');
            $table->timestamp('unsent_at')->nullable()->after('channel');
        });
    }

    public function down(): void
    {
        Schema::table('ticket_messages', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('reply_to_id');
            $table->dropColumn(['mentions', 'unsent_at']);
        });
    }
};
