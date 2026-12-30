<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refresh_tokens', function (Blueprint $table) {
            $table->id();

            $table->foreignId('session_id')
                ->constrained('user_sessions')
                ->restrictOnDelete();

            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('replaced_by_id')->nullable();
            $table->timestamps();

            $table->unique(
                ['session_id', 'id'],
                'refresh_tokens_session_id_unique'
            );
            $table->unique(
                'replaced_by_id',
                'refresh_tokens_replaced_by_unique'
            );
            $table->index(
                ['session_id', 'replaced_by_id'],
                'refresh_tokens_session_replacement_index'
            );
            $table->foreign(
                ['session_id', 'replaced_by_id'],
                'refresh_tokens_replaced_by_same_session_foreign'
            )
                ->references(['session_id', 'id'])
                ->on('refresh_tokens')
                ->restrictOnDelete();

            $table->index(
                ['session_id', 'consumed_at', 'revoked_at'],
                'refresh_tokens_session_state_index'
            );
            $table->index('expires_at', 'refresh_tokens_expires_at_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refresh_tokens');
    }
};
