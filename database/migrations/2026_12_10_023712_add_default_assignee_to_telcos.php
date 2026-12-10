<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Who on our team gets this company's new tickets. Empty leaves them for anyone to take. */
    public function up(): void
    {
        Schema::table('telcos', function (Blueprint $table) {
            $table->foreignId('default_assignee_id')->nullable()->after('account_manager_id')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('telcos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('default_assignee_id');
        });
    }
};
