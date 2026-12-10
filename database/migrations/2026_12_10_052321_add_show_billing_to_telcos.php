<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telcos', function (Blueprint $table) {
            // Whether their managers see Billing in the portal and get bills by email. Off until we turn it on.
            $table->boolean('show_billing')->default(false)->after('billing_email');
        });
    }

    public function down(): void
    {
        Schema::table('telcos', function (Blueprint $table) {
            $table->dropColumn('show_billing');
        });
    }
};
