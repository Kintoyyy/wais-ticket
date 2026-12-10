<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloudflare_hostnames', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cloudflare_zone_id')->constrained()->cascadeOnDelete();
            $table->string('record_id', 64)->unique();
            $table->string('name');
            $table->string('type', 10);
            $table->string('content', 500)->nullable();
            $table->boolean('proxied')->default(false);
            $table->foreignId('cloudflare_tunnel_id')->nullable()->constrained()->nullOnDelete();
            // Where the tunnel sends it, such as http://10.0.0.5:8006.
            $table->string('service', 500)->nullable();
            // Follows its tunnel's or domain's company, unless someone picked one for it.
            $table->foreignId('telco_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('telco_picked')->default(false);
            $table->timestamps();
            $table->index(['telco_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cloudflare_hostnames');
    }
};
