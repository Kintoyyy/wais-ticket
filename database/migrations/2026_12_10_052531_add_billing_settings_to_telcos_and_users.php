<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telcos', function (Blueprint $table) {
            $table->boolean('email_bills')->default(true)->after('show_billing');
            // Empty uses the number in Settings.
            $table->unsignedSmallInteger('bill_days_before')->nullable()->after('email_bills');
            // Printed on their bills and Billing page, such as which reference to use.
            $table->text('billing_instructions')->nullable()->after('bill_days_before');
        });

        Schema::table('users', function (Blueprint $table) {
            // How companies pay this person: a list of {name, account, qr}, the QR being an image path.
            $table->json('ways_to_pay')->nullable()->after('payment_details');
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('ways_to_pay'));
        Schema::table('telcos', fn (Blueprint $table) => $table->dropColumn(['email_bills', 'bill_days_before', 'billing_instructions']));
    }
};
