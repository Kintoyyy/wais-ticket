<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloudflare_tunnels', function (Blueprint $table) {
            $table->id();
            $table->string('tunnel_id', 64)->unique();
            $table->string('name');
            $table->string('status', 30)->nullable();
            $table->unsignedSmallInteger('connectors')->default(0);
            // Routes set in Cloudflare; false when they live in the tunnel's own config file.
            $table->boolean('remote_config')->default(false);
            $table->timestamp('active_at')->nullable();
            $table->foreignId('telco_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cloudflare_tunnels');
    }
};
