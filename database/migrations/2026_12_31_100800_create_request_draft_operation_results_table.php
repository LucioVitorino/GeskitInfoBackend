<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_draft_operation_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_draft_operation_id')
                ->unique('request_draft_operation_results_operation_unique');
            $table->foreign('request_draft_operation_id', 'rdo_operation_results_operation_fk')
                ->references('id')
                ->on('request_draft_operations')
                ->restrictOnDelete();
            $table->enum('status', ['PENDENTE', 'APLICADA', 'REJEITADA']);
            $table->string('result_code', 100)->nullable();
            $table->json('response_body')->nullable();
            $table->timestamp('processed_at');
            $table->timestamps();

            $table->index(
                ['status', 'processed_at'],
                'request_draft_operation_results_status_time_index'
            );
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_draft_operation_results_validate_status_transition
                BEFORE UPDATE ON request_draft_operation_results
                FOR EACH ROW
                BEGIN
                    IF OLD.status <> NEW.status
                       AND NOT (OLD.status = 'PENDENTE' AND NEW.status IN ('APLICADA', 'REJEITADA')) THEN
                        SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'Invalid operation result status transition';
                    END IF;
                END
                SQL);

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_draft_operation_results_prevent_delete
                BEFORE DELETE ON request_draft_operation_results
                FOR EACH ROW
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Operation results must be preserved for idempotent retries'
                SQL);
        } else {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_draft_operation_results_validate_status_transition
                BEFORE UPDATE OF status ON request_draft_operation_results
                FOR EACH ROW
                WHEN OLD.status <> NEW.status
                  AND NOT (OLD.status = 'PENDENTE' AND NEW.status IN ('APLICADA', 'REJEITADA'))
                BEGIN
                    SELECT RAISE(ABORT, 'Invalid operation result status transition');
                END
                SQL);

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_draft_operation_results_prevent_delete
                BEFORE DELETE ON request_draft_operation_results
                FOR EACH ROW
                BEGIN
                    SELECT RAISE(ABORT, 'Operation results must be preserved for idempotent retries');
                END
                SQL);
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS request_draft_operation_results_validate_status_transition');
        DB::unprepared('DROP TRIGGER IF EXISTS request_draft_operation_results_prevent_delete');
        Schema::dropIfExists('request_draft_operation_results');
    }
};
