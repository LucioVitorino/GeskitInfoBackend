<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('requests', function (Blueprint $table) {
            $table->id();

            $table->foreignId('request_draft_id')
                ->unique('requests_source_draft_unique');
            $table->foreignId('technician_user_id')
                ->constrained('users')
                ->restrictOnDelete();
            $table->foreignId('created_by_session_id');
            $table->foreignId('solicitante_user_id')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();

            $table->enum('status', [
                'AGUARDANDO_LEVANTAMENTO',
                'PENDENTE',
                'CANCELADO_PELO_TECNICO',
                'LEVANTAMENTO_CANCELADO',
                'DEVOLVIDO',
            ])->default('AGUARDANDO_LEVANTAMENTO');
            $table->timestamps();
            $table->softDeletes();

            $table->index(
                ['request_draft_id', 'technician_user_id'],
                'requests_draft_technician_index'
            );
            $table->index(
                ['technician_user_id', 'created_by_session_id'],
                'requests_technician_session_index'
            );
            $table->foreign(
                ['request_draft_id', 'technician_user_id'],
                'requests_draft_technician_foreign'
            )
                ->references(['id', 'technician_user_id'])
                ->on('request_drafts')
                ->restrictOnDelete();
            $table->foreign(
                ['technician_user_id', 'created_by_session_id'],
                'requests_technician_session_foreign'
            )
                ->references(['user_id', 'id'])
                ->on('user_sessions')
                ->restrictOnDelete();

            $table->index(
                ['technician_user_id', 'status'],
                'requests_technician_status_index'
            );
            $table->index(
                ['solicitante_user_id', 'status'],
                'requests_solicitante_status_index'
            );
            $table->index('status', 'requests_status_index');
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(<<<'SQL'
                ALTER TABLE requests
                ADD CONSTRAINT requests_solicitante_not_technician_check
                CHECK (
                    solicitante_user_id IS NULL
                    OR solicitante_user_id <> technician_user_id
                ) ENFORCED
                SQL);
        } else {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER requests_solicitante_not_technician_insert
                BEFORE INSERT ON requests
                FOR EACH ROW
                WHEN NEW.solicitante_user_id IS NOT NULL
                  AND NEW.solicitante_user_id = NEW.technician_user_id
                BEGIN
                    SELECT RAISE(ABORT, 'Solicitante cannot be the technician');
                END
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER requests_solicitante_not_technician_update
                BEFORE UPDATE ON requests
                FOR EACH ROW
                WHEN NEW.solicitante_user_id IS NOT NULL
                  AND NEW.solicitante_user_id = NEW.technician_user_id
                BEGIN
                    SELECT RAISE(ABORT, 'Solicitante cannot be the technician');
                END
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('requests');
    }
};
