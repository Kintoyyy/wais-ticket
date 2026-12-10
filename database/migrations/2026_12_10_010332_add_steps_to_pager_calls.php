<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pager_calls', function (Blueprint $table) {
            // How far down the list of ways to reach them it has gone, and when the last of those started.
            $table->unsignedTinyInteger('steps_done')->default(0)->after('rings');
            $table->dateTime('step_at')->nullable()->after('steps_done');
        });
    }

    public function down(): void
    {
        Schema::table('pager_calls', fn (Blueprint $table) => $table->dropColumn(['steps_done', 'step_at']));
    }
};
