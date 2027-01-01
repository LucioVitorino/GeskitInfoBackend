<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_code_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_code_id')
                ->constrained('request_codes')
                ->restrictOnDelete();
            $table->foreignId('actor_user_id')
                ->constrained('users')
                ->restrictOnDelete();
            $table->enum('event_type', ['EMITIDO', 'INVALIDADO']);
            $table->timestamp('occurred_at')->useCurrent();

            $table->index(
                ['request_code_id', 'occurred_at'],
                'request_code_events_code_time_index'
            );
            $table->unique(
                ['request_code_id', 'event_type'],
                'request_code_events_code_type_unique'
            );
        });

        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_code_events_prevent_update
                BEFORE UPDATE ON request_code_events
                FOR EACH ROW
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'request_code_events is append-only'
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_code_events_prevent_delete
                BEFORE DELETE ON request_code_events
                FOR EACH ROW
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'request_code_events is append-only'
                SQL);
        } elseif ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_code_events_prevent_update
                BEFORE UPDATE ON request_code_events
                BEGIN
                    SELECT RAISE(ABORT, 'request_code_events is append-only');
                END
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_code_events_prevent_delete
                BEFORE DELETE ON request_code_events
                BEGIN
                    SELECT RAISE(ABORT, 'request_code_events is append-only');
                END
                SQL);
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS request_code_events_prevent_update');
        DB::unprepared('DROP TRIGGER IF EXISTS request_code_events_prevent_delete');
        Schema::dropIfExists('request_code_events');
    }
};
