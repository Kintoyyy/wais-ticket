<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('librenms_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telco_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('base_url');
            $table->text('api_token');
            $table->boolean('allow_http')->default(false);
            $table->string('api_style', 10)->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->unsignedSmallInteger('hold_minutes')->default(5);
            $table->unsignedSmallInteger('recovery_minutes')->default(10);
            $table->unsignedSmallInteger('mass_outage_devices')->default(10);
            $table->timestamp('devices_synced_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('failing_since')->nullable();
            $table->timestamp('failure_notified_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('sites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telco_id')->constrained()->cascadeOnDelete();
            $table->foreignId('librenms_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('librenms_location_id')->nullable();
            $table->string('name');
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['librenms_connection_id', 'librenms_location_id'], 'sites_librenms_unique');
        });

        Schema::create('assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telco_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('assets')->nullOnDelete();
            $table->foreignId('librenms_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('librenms_device_id')->nullable();
            $table->string('name');
            $table->string('hostname')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('os')->nullable();
            $table->string('hardware')->nullable();
            $table->string('version')->nullable();
            $table->boolean('is_up')->nullable();
            // Null follows the OS default (MikroTik and servers are in scope); staff can override.
            $table->boolean('in_scope')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->unique(['librenms_connection_id', 'librenms_device_id'], 'assets_librenms_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assets');
        Schema::dropIfExists('sites');
        Schema::dropIfExists('librenms_connections');
    }
};
