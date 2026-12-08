<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telcos', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code', 12)->unique();
            $table->string('logo_path')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('account_manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('asn', 20)->nullable();
            $table->string('technology')->nullable();
            $table->text('coverage_areas')->nullable();
            $table->unsignedInteger('subscriber_count')->nullable();
            $table->json('upstreams')->nullable();
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            // Null for our own staff; set for a telco's staff.
            $table->foreignId('telco_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('role', 30);
            $table->string('phone', 40)->nullable();
            $table->string('telegram_chat_id', 40)->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_available')->default(true);
            $table->text('app_authentication_secret')->nullable();
            $table->text('app_authentication_recovery_codes')->nullable();
        });

        Schema::create('telco_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telco_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('position')->nullable();
            $table->unsignedTinyInteger('escalation_level')->default(1);
            $table->string('phone', 40)->nullable();
            $table->string('email')->nullable();
            $table->string('preferred_channel', 20)->nullable();
            $table->string('available_hours')->nullable();
            $table->string('instructions')->nullable();
            $table->timestamps();
        });

        Schema::create('telco_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telco_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->text('in_scope')->nullable();
            $table->text('out_of_scope')->nullable();
            $table->string('support_hours')->nullable();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->timestamps();
        });

        Schema::create('telco_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telco_id')->constrained()->cascadeOnDelete();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('category', 30);
            $table->string('title');
            $table->text('body');
            $table->boolean('is_pinned')->default(false);
            $table->boolean('is_shared')->default(false);
            $table->dateTime('expires_at')->nullable();
            $table->date('review_on')->nullable();
            $table->timestamps();
        });

        Schema::create('maintenance_windows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telco_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->text('details')->nullable();
            $table->string('approved_by')->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maintenance_windows');
        Schema::dropIfExists('telco_notes');
        Schema::dropIfExists('telco_contracts');
        Schema::dropIfExists('telco_contacts');
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['telco_id']);
            $table->dropColumn(['telco_id', 'role', 'phone', 'telegram_chat_id', 'is_active', 'is_available',
                'app_authentication_secret', 'app_authentication_recovery_codes']);
        });
        Schema::dropIfExists('telcos');
    }
};
