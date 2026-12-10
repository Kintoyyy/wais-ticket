<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            // From LibreNMS: the device's own name (a MikroTik's identity) and its description there.
            $table->string('sys_name')->nullable()->after('hostname');
            $table->string('description')->nullable()->after('sys_name');
        });
    }

    public function down(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            $table->dropColumn(['sys_name', 'description']);
        });
    }
};
