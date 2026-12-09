<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->text('ntfy_topic')->nullable()->after('telegram_chat_id'));

        Schema::table('tickets', function (Blueprint $table) {
            // Empty on tickets from before this, so old ones never ring.
            $table->dateTime('urgent_since')->nullable()->index();
            $table->dateTime('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by_id')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('pager_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('rings')->default(0);
            $table->string('error')->nullable();
            $table->dateTime('next_at')->nullable();
            $table->dateTime('stopped_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pager_calls');

        Schema::table('tickets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('acknowledged_by_id');
            $table->dropIndex(['urgent_since']);
            $table->dropColumn(['urgent_since', 'acknowledged_at']);
        });

        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('ntfy_topic'));
    }
};
