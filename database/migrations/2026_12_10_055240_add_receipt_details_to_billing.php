<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telcos', function (Blueprint $table) {
            $table->text('billing_address')->nullable();
            $table->string('tin', 30)->nullable();
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->timestamp('receipt_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('telcos', function (Blueprint $table) {
            $table->dropColumn(['billing_address', 'tin']);
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn('receipt_sent_at');
        });
    }
};
