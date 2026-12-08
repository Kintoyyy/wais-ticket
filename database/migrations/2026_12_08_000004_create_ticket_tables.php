<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->string('number', 20)->nullable()->unique();
            $table->foreignId('telco_id')->constrained()->restrictOnDelete();
            $table->foreignId('issue_type_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('requester_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('contact_name')->nullable();
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('asset_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 20)->default('incident');
            $table->string('status', 20)->default('new');
            $table->string('severity', 2)->default('s3');
            $table->string('source', 20);
            $table->string('subject');
            $table->text('description');
            $table->json('answers')->nullable();
            $table->unsignedInteger('subscribers_affected')->nullable();
            $table->string('telco_reference')->nullable();
            $table->string('vendor_reference')->nullable();
            $table->string('close_reason', 30)->nullable();
            $table->foreignId('merged_into_id')->nullable()->constrained('tickets')->nullOnDelete();
            $table->foreignId('follow_up_to_id')->nullable()->constrained('tickets')->nullOnDelete();
            $table->timestamp('first_responded_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamps();
            $table->index(['telco_id', 'status']);
            $table->index(['assignee_id', 'status']);
            $table->index(['status', 'severity']);
        });

        Schema::create('ticket_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            // Internal unless the author explicitly replies to the telco.
            $table->boolean('is_internal')->default(true);
            $table->string('channel', 20);
            $table->timestamps();
            $table->index(['ticket_id', 'is_internal']);
        });

        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ticket_message_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('path');
            $table->string('name');
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size');
            $table->timestamps();
        });

        Schema::create('ticket_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 40);
            $table->json('data')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('ticket_watchers', function (Blueprint $table) {
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['ticket_id', 'user_id']);
        });

        Schema::create('canned_replies', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('body');
            $table->timestamps();
        });

        Schema::create('monitor_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telco_id')->constrained()->cascadeOnDelete();
            $table->foreignId('librenms_connection_id')->constrained()->cascadeOnDelete();
            $table->foreignId('asset_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('ticket_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('external_id');
            $table->unsignedBigInteger('device_id');
            $table->unsignedBigInteger('rule_id');
            $table->string('rule_name')->nullable();
            $table->string('severity', 20);
            // LibreNMS reuses alert IDs: set while this episode is open, null once it clears.
            $table->string('open_key', 60)->nullable()->unique();
            $table->timestamp('raised_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('cleared_at')->nullable();
            $table->timestamps();
            $table->index(['telco_id', 'cleared_at']);
            $table->index(['librenms_connection_id', 'device_id', 'rule_id'], 'monitor_alerts_device_rule');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('monitor_alerts');
        Schema::dropIfExists('canned_replies');
        Schema::dropIfExists('ticket_watchers');
        Schema::dropIfExists('ticket_events');
        Schema::dropIfExists('attachments');
        Schema::dropIfExists('ticket_messages');
        Schema::dropIfExists('tickets');
    }
};
