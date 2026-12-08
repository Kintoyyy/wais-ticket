<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Amounts are whole centavos, so sums never pick up rounding errors.
        Schema::create('retainers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telco_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->string('cycle', 20);
            $table->unsignedTinyInteger('due_day');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->unsignedSmallInteger('included_hours')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telco_id')->constrained()->restrictOnDelete();
            // Set only on charges the retainer made by itself.
            $table->foreignId('retainer_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('type', 20);
            $table->unsignedBigInteger('amount');
            $table->date('occurred_on');
            $table->date('due_on')->nullable();
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->string('method', 20)->nullable();
            $table->string('reference', 100)->nullable();
            $table->text('note')->nullable();
            $table->string('proof_path')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('reminded_on')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason')->nullable();
            $table->timestamps();
            // A period is only ever charged once.
            $table->unique(['retainer_id', 'period_start']);
            $table->index(['telco_id', 'occurred_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
        Schema::dropIfExists('retainers');
    }
};
