<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_draft_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_draft_id');
            $table->foreignId('technician_user_id');
            $table->foreignId('submitted_by_session_id');
            $table->foreignId('equipment_id')
                ->constrained('equipments')
                ->restrictOnDelete();

            $table->uuid('operation_id');
            $table->unsignedBigInteger('sequence_number');
            $table->enum('operation_type', ['ADICIONAR', 'REMOVER']);
            $table->char('payload_hash', 64);
            $table->timestamp('received_at')->useCurrent();

            $table->unique(
                ['request_draft_id', 'operation_id'],
                'request_draft_operations_idempotency_unique'
            );
            $table->unique(
                ['request_draft_id', 'sequence_number'],
                'request_draft_operations_sequence_unique'
            );
            $table->index(
                ['request_draft_id', 'equipment_id'],
                'request_draft_operations_equipment_index'
            );
            $table->foreign(
                ['request_draft_id', 'technician_user_id'],
                'request_draft_operations_draft_owner_foreign'
            )
                ->references(['id', 'technician_user_id'])
                ->on('request_drafts')
                ->restrictOnDelete();
            $table->foreign(
                ['technician_user_id', 'submitted_by_session_id'],
                'request_draft_operations_session_owner_foreign'
            )
                ->references(['user_id', 'id'])
                ->on('user_sessions')
                ->restrictOnDelete();
        });

        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_draft_operations_prevent_update
                BEFORE UPDATE ON request_draft_operations
                FOR EACH ROW
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'request_draft_operations is append-only'
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_draft_operations_prevent_delete
                BEFORE DELETE ON request_draft_operations
                FOR EACH ROW
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'request_draft_operations is append-only'
                SQL);
        } elseif ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_draft_operations_prevent_update
                BEFORE UPDATE ON request_draft_operations
                BEGIN
                    SELECT RAISE(ABORT, 'request_draft_operations is append-only');
                END
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_draft_operations_prevent_delete
                BEFORE DELETE ON request_draft_operations
                BEGIN
                    SELECT RAISE(ABORT, 'request_draft_operations is append-only');
                END
                SQL);
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS request_draft_operations_prevent_update');
        DB::unprepared('DROP TRIGGER IF EXISTS request_draft_operations_prevent_delete');
        Schema::dropIfExists('request_draft_operations');
    }
};
