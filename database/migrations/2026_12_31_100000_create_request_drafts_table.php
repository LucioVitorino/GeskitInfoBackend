<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_drafts', function (Blueprint $table) {
            $table->id();

            $table->foreignId('technician_user_id')
                ->constrained('users')
                ->restrictOnDelete();
            $table->foreignId('user_session_id');

            $table->enum('status', [
                'EM_COMPOSICAO',
                'EXPIRADO',
                'CANCELADO',
                'REGISTADO',
            ])->default('EM_COMPOSICAO');
            $table->timestamp('last_activity_at');
            $table->unsignedBigInteger('last_processed_operation_sequence')->default(0);

            // MySQL and SQLite permit multiple NULL values in a unique index.
            // This reserves one generated slot only while the draft is composing.
            $table->unsignedBigInteger('active_technician_id')
                ->nullable()
                ->storedAs("CASE WHEN status = 'EM_COMPOSICAO' THEN technician_user_id ELSE NULL END");

            $table->timestamps();

            $table->unique(
                'active_technician_id',
                'request_drafts_one_active_per_technician_unique'
            );
            $table->unique(
                ['id', 'technician_user_id'],
                'request_drafts_id_technician_unique'
            );
            $table->foreign(
                ['technician_user_id', 'user_session_id'],
                'request_drafts_technician_session_foreign'
            )
                ->references(['user_id', 'id'])
                ->on('user_sessions')
                ->restrictOnDelete();
            $table->index(
                ['technician_user_id', 'status'],
                'request_drafts_technician_status_index'
            );
            $table->index('user_session_id', 'request_drafts_session_index');
            $table->index(
                ['technician_user_id', 'user_session_id'],
                'request_drafts_technician_session_index'
            );
            $table->index('last_activity_at', 'request_drafts_activity_index');
        });

        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_drafts_prevent_terminal_reactivation
                BEFORE UPDATE ON request_drafts
                FOR EACH ROW
                BEGIN
                    IF OLD.status IN ('EXPIRADO', 'CANCELADO', 'REGISTADO')
                       AND NEW.status <> OLD.status THEN
                        SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'Terminal request drafts cannot change status';
                    END IF;
                END
                SQL);
        } elseif ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_drafts_prevent_terminal_reactivation
                BEFORE UPDATE ON request_drafts
                FOR EACH ROW
                WHEN OLD.status IN ('EXPIRADO', 'CANCELADO', 'REGISTADO')
                  AND NEW.status <> OLD.status
                BEGIN
                    SELECT RAISE(ABORT, 'Terminal request drafts cannot change status');
                END
                SQL);
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS request_drafts_prevent_terminal_reactivation');
        Schema::dropIfExists('request_drafts');
    }
};
