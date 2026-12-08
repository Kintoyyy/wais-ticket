<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sla_targets', function (Blueprint $table) {
            $table->id();
            // Null is the default for every company.
            $table->foreignId('telco_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('severity', 2);
            $table->unsignedInteger('response_minutes');
            $table->unsignedInteger('resolve_minutes');
            $table->boolean('business_hours')->default(false);
            $table->timestamps();
            $table->unique(['telco_id', 'severity']);
        });

        Schema::create('holidays', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('on_call_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->timestamps();
            $table->index(['starts_at', 'ends_at']);
        });

        Schema::create('outages', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('status', 20);
            $table->text('root_cause')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('outage_updates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outage_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20);
            $table->text('body');
            $table->timestamps();
        });

        Schema::table('tickets', function (Blueprint $table) {
            $table->timestamp('response_due_at')->nullable();
            $table->timestamp('resolve_due_at')->nullable()->index();
            $table->foreignId('outage_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('rating')->nullable();
            $table->text('rating_comment')->nullable();
        });

        // One row per alert already sent, so nobody is told twice.
        Schema::create('escalations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 30);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['ticket_id', 'kind']);
        });

        Schema::create('time_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('minutes');
            $table->string('note')->nullable();
            $table->timestamps();
        });

        Schema::create('change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telco_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title');
            $table->string('risk', 10);
            $table->text('plan');
            $table->text('rollback_plan');
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->string('status', 20);
            $table->foreignId('decided_by_id')->nullable()->constrained('users')->nullOnDelete();
            // Kept as text too, for approvals given by phone.
            $table->string('decided_by_name')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });

        Schema::create('inbound_emails', function (Blueprint $table) {
            $table->id();
            $table->string('message_id')->unique();
            $table->string('from_email');
            $table->string('from_name')->nullable();
            $table->string('subject');
            $table->mediumText('body')->nullable();
            $table->json('files')->nullable();
            $table->string('status', 20)->index();
            $table->string('reason')->nullable();
            $table->foreignId('ticket_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('tool_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telco_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('base_url');
            $table->string('username')->nullable();
            $table->text('secret')->nullable();
            $table->boolean('allow_insecure')->default(false);
            $table->boolean('is_enabled')->default(true);
            $table->timestamps();
            $table->unique(['telco_id', 'kind']);
        });

        Schema::create('monthly_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telco_id')->constrained()->cascadeOnDelete();
            $table->date('month');
            $table->json('data');
            $table->text('summary')->nullable();
            $table->boolean('show_time')->default(false);
            $table->foreignId('shared_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('shared_at')->nullable();
            $table->timestamps();
            $table->unique(['telco_id', 'month']);
        });
    }

    public function down(): void
    {
        foreach (['monthly_reports', 'tool_connections', 'inbound_emails', 'change_requests', 'time_entries', 'escalations'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::table('tickets', function (Blueprint $table) {
            $table->dropForeign(['outage_id']);
            $table->dropIndex(['resolve_due_at']);
            $table->dropColumn(['response_due_at', 'resolve_due_at', 'outage_id', 'rating', 'rating_comment']);
        });

        foreach (['outage_updates', 'outages', 'on_call_shifts', 'holidays', 'sla_targets'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
