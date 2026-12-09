<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attachments', function (Blueprint $table) {
            // A file belongs to either a ticket or a company note.
            $table->foreignId('ticket_id')->nullable()->change();
            $table->foreignId('telco_note_id')->nullable()->after('ticket_message_id')->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        DB::table('attachments')->whereNotNull('telco_note_id')->delete();

        Schema::table('attachments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('telco_note_id');
            $table->foreignId('ticket_id')->nullable(false)->change();
        });
    }
};
