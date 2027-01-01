<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')
                ->nullable()
                ->unique('request_codes_request_unique')
                ->constrained('requests')
                ->nullOnDelete();
            $table->string('public_code', 64)->unique();
            $table->timestamp('issued_at')->useCurrent();
            $table->timestamps();
        });

        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_codes_require_request_on_insert
                BEFORE INSERT ON request_codes
                FOR EACH ROW
                BEGIN
                    IF NEW.request_id IS NULL THEN
                        SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'A request code must be issued for a request';
                    END IF;
                END
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_codes_prevent_update
                BEFORE UPDATE ON request_codes
                FOR EACH ROW
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'request_codes is append-only'
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_codes_prevent_delete
                BEFORE DELETE ON request_codes
                FOR EACH ROW
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'request_codes is append-only'
                SQL);
        } elseif ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_codes_require_request_on_insert
                BEFORE INSERT ON request_codes
                FOR EACH ROW
                WHEN NEW.request_id IS NULL
                BEGIN
                    SELECT RAISE(ABORT, 'A request code must be issued for a request');
                END
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_codes_prevent_update
                BEFORE UPDATE OF public_code ON request_codes
                BEGIN
                    SELECT RAISE(ABORT, 'request_codes is append-only');
                END
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_codes_prevent_delete
                BEFORE DELETE ON request_codes
                BEGIN
                    SELECT RAISE(ABORT, 'request_codes is append-only');
                END
                SQL);
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS request_codes_require_request_on_insert');
        DB::unprepared('DROP TRIGGER IF EXISTS request_codes_prevent_update');
        DB::unprepared('DROP TRIGGER IF EXISTS request_codes_prevent_delete');
        Schema::dropIfExists('request_codes');
    }
};
