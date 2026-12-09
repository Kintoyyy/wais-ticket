<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('monitor_alerts', function (Blueprint $table) {
            // What exactly failed, such as one port.
            $table->string('fault', 500)->nullable();
            $table->boolean('is_acknowledged')->default(false);
            $table->timestamp('dismissed_at')->nullable();
            $table->foreignId('dismissed_by_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('monitor_alerts', function (Blueprint $table) {
            $table->dropForeign(['dismissed_by_id']);
            $table->dropColumn(['fault', 'is_acknowledged', 'dismissed_at', 'dismissed_by_id']);
        });
    }
};
