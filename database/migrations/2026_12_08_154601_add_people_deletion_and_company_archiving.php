<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Kept, so past tickets still show who did what.
            $table->softDeletes();
            // So restoring a company gives access back only to people who had it.
            $table->boolean('disabled_with_company')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['deleted_at', 'disabled_with_company']);
        });
    }
};
