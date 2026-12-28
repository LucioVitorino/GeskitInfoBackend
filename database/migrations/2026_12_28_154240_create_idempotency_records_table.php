<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_records', function (Blueprint $table) {
            $table->id();

            $table->string('idempotency_key', 255);
            $table->string('actor_scope', 100);
            $table->string('endpoint', 255);

            $table->char('payload_hash', 64);

            $table->unsignedSmallInteger('response_status')->nullable();
            $table->json('response_body')->nullable();

            $table->timestamps();

            $table->unique(
                ['actor_scope', 'endpoint', 'idempotency_key'],
                'idempotency_records_scope_endpoint_key_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_records');
    }
};