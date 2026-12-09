<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Where it is in the Resend inbox.
        Schema::table('inbound_emails', function (Blueprint $table) {
            $table->string('resend_id', 36)->nullable()->unique();
            $table->string('thread_id', 36)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('inbound_emails', function (Blueprint $table) {
            $table->dropUnique(['resend_id']);
            $table->dropIndex(['thread_id']);
            $table->dropColumn(['resend_id', 'thread_id']);
        });
    }
};
