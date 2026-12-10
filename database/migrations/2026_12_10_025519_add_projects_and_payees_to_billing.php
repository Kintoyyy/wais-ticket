<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One-time work, such as a server setup or revamp, paid all at once or in stages.
        Schema::create('projects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telco_id')->constrained()->restrictOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            // Who the company pays. Empty means the business.
            $table->foreignId('payee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('agreed_on');
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // A company may have several retainers, each paid to one of us or to the business.
        Schema::table('retainers', function (Blueprint $table) {
            $table->index('telco_id');
        });
        Schema::table('retainers', function (Blueprint $table) {
            $table->dropUnique(['telco_id']);
            $table->string('title')->nullable()->after('telco_id');
            $table->foreignId('payee_id')->nullable()->after('title')->constrained('users')->nullOnDelete();
            // When the business is paid: how we share it. Only our staff see this.
            $table->json('split')->nullable()->after('notes');
        });

        Schema::table('transactions', function (Blueprint $table) {
            // A payment says which retainer or project it is for. Old ones that don't cover the oldest charges first.
            $table->foreignId('project_id')->nullable()->after('retainer_id')->constrained()->restrictOnDelete();
            $table->timestamp('billed_at')->nullable()->after('reminded_on');
            $table->date('company_reminded_on')->nullable()->after('billed_at');
            // Payments may now name a retainer and cover the same period as its charge, even in parts.
            // Charges stay one per period: the ledger locks the retainer while it adds them.
            $table->index('retainer_id');
        });
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropUnique(['retainer_id', 'period_start']);
        });

        // Proof of payment a company sends from the portal. It counts once an admin accepts it.
        Schema::create('payment_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telco_id')->constrained()->restrictOnDelete();
            $table->foreignId('retainer_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->date('paid_on');
            $table->string('method', 20);
            $table->string('reference', 100)->nullable();
            $table->text('note')->nullable();
            $table->string('proof_path');
            $table->foreignId('submitted_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('pending');
            $table->foreignId('reviewed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('reject_reason')->nullable();
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'telco_id']);
        });

        Schema::table('users', function (Blueprint $table) {
            // Where companies send money owed to this person, such as a GCash number or bank account.
            $table->text('payment_details')->nullable()->after('phone');
        });

        Schema::table('telcos', function (Blueprint $table) {
            // Bills go to the company's managers, and here too.
            $table->string('billing_email')->nullable()->after('code');
        });
    }

    public function down(): void
    {
        Schema::table('telcos', fn (Blueprint $table) => $table->dropColumn('billing_email'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('payment_details'));
        Schema::dropIfExists('payment_submissions');
        Schema::table('transactions', function (Blueprint $table) {
            $table->unique(['retainer_id', 'period_start']);
            $table->dropIndex(['retainer_id']);
            $table->dropConstrainedForeignId('project_id');
            $table->dropColumn(['billed_at', 'company_reminded_on']);
        });
        Schema::table('retainers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payee_id');
            $table->dropColumn(['title', 'split']);
            $table->unique('telco_id');
            $table->dropIndex(['telco_id']);
        });
        Schema::dropIfExists('projects');
    }
};
