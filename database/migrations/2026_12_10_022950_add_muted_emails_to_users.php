<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The kinds of email a staff member turned off. Empty means they get them all. */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('muted_emails')->nullable()->after('phone');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('muted_emails');
        });
    }
};
