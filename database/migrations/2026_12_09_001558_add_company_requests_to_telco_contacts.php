<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telco_contacts', function (Blueprint $table) {
            $table->boolean('added_by_company')->default(false);
            $table->dateTime('delete_asked_at')->nullable();
            $table->foreignId('delete_asked_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('delete_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('telco_contacts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delete_asked_by_id');
            $table->dropColumn(['added_by_company', 'delete_asked_at', 'delete_reason']);
        });
    }
};
