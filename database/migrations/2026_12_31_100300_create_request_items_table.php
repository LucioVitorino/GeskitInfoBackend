<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')
                ->constrained('requests')
                ->restrictOnDelete();
            $table->foreignId('equipment_id')
                ->constrained('equipments')
                ->restrictOnDelete();
            $table->timestamps();

            $table->unique(
                ['request_id', 'equipment_id'],
                'request_items_request_equipment_unique'
            );
            $table->index('equipment_id', 'request_items_equipment_index');
        });

        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_items_prevent_update
                BEFORE UPDATE ON request_items
                FOR EACH ROW
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'request_items is historical and immutable'
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_items_prevent_delete
                BEFORE DELETE ON request_items
                FOR EACH ROW
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'request_items is historical and immutable'
                SQL);
        } elseif ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_items_prevent_update
                BEFORE UPDATE ON request_items
                FOR EACH ROW
                BEGIN
                    SELECT RAISE(ABORT, 'request_items is historical and immutable');
                END
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_items_prevent_delete
                BEFORE DELETE ON request_items
                FOR EACH ROW
                BEGIN
                    SELECT RAISE(ABORT, 'request_items is historical and immutable');
                END
                SQL);
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS request_items_prevent_update');
        DB::unprepared('DROP TRIGGER IF EXISTS request_items_prevent_delete');
        Schema::dropIfExists('request_items');
    }
};
