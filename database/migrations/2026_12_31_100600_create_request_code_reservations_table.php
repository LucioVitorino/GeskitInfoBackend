<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_code_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_code_id')
                ->constrained('request_codes')
                ->restrictOnDelete();
            $table->foreignId('solicitante_user_id')
                ->constrained('users')
                ->restrictOnDelete();

            $table->enum('status', [
                'ATIVA',
                'LIBERTADA',
                'EXPIRADA',
                'CONFIRMADA',
            ])->default('ATIVA');
            $table->timestamp('expires_at');
            $table->timestamp('closed_at')->nullable();

            // Historical reservations remain; only active rows occupy this slot.
            $table->unsignedBigInteger('active_request_code_id')
                ->nullable()
                ->storedAs("CASE WHEN status = 'ATIVA' THEN request_code_id ELSE NULL END");

            $table->timestamps();

            $table->unique(
                'active_request_code_id',
                'request_code_reservations_one_active_per_request_unique'
            );
            $table->index(
                ['request_code_id', 'status'],
                'request_code_reservations_code_status_index'
            );
            $table->index(
                ['solicitante_user_id', 'status'],
                'request_code_reservations_solicitante_status_index'
            );
            $table->index(
                ['status', 'expires_at'],
                'request_code_reservations_status_expiry_index'
            );
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(<<<'SQL'
                ALTER TABLE request_code_reservations
                ADD CONSTRAINT request_code_reservations_closed_at_check
                CHECK (
                    (status = 'ATIVA' AND closed_at IS NULL)
                    OR
                    (status IN ('LIBERTADA', 'EXPIRADA', 'CONFIRMADA')
                        AND closed_at IS NOT NULL)
                ) ENFORCED
                SQL);
        } else {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_code_reservations_closed_at_insert
                BEFORE INSERT ON request_code_reservations
                FOR EACH ROW
                WHEN NOT (
                    (NEW.status = 'ATIVA' AND NEW.closed_at IS NULL)
                    OR
                    (NEW.status IN ('LIBERTADA', 'EXPIRADA', 'CONFIRMADA')
                        AND NEW.closed_at IS NOT NULL)
                )
                BEGIN
                    SELECT RAISE(ABORT, 'Reservation status and closed_at do not match');
                END
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_code_reservations_closed_at_update
                BEFORE UPDATE ON request_code_reservations
                FOR EACH ROW
                WHEN NOT (
                    (NEW.status = 'ATIVA' AND NEW.closed_at IS NULL)
                    OR
                    (NEW.status IN ('LIBERTADA', 'EXPIRADA', 'CONFIRMADA')
                        AND NEW.closed_at IS NOT NULL)
                )
                BEGIN
                    SELECT RAISE(ABORT, 'Reservation status and closed_at do not match');
                END
                SQL);
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS request_code_reservations_closed_at_insert');
        DB::unprepared('DROP TRIGGER IF EXISTS request_code_reservations_closed_at_update');
        Schema::dropIfExists('request_code_reservations');
    }
};
