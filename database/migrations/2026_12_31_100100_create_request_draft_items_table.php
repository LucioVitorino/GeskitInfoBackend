<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_draft_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_draft_id')
                ->constrained('request_drafts')
                ->restrictOnDelete();
            $table->foreignId('equipment_id')
                ->constrained('equipments')
                ->restrictOnDelete();
            $table->timestamps();

            $table->unique(
                ['request_draft_id', 'equipment_id'],
                'request_draft_items_draft_equipment_unique'
            );
            $table->index('equipment_id', 'request_draft_items_equipment_index');
        });

        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_draft_items_require_composing_insert
                BEFORE INSERT ON request_draft_items
                FOR EACH ROW
                BEGIN
                    IF NOT EXISTS (
                        SELECT 1 FROM request_drafts
                        WHERE id = NEW.request_draft_id
                          AND status = 'EM_COMPOSICAO'
                    ) THEN
                        SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'Request draft is not composing';
                    END IF;
                END
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_draft_items_require_composing_delete
                BEFORE DELETE ON request_draft_items
                FOR EACH ROW
                BEGIN
                    IF NOT EXISTS (
                        SELECT 1 FROM request_drafts
                        WHERE id = OLD.request_draft_id
                          AND status = 'EM_COMPOSICAO'
                    ) THEN
                        SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'Request draft is not composing';
                    END IF;
                END
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_draft_items_require_composing_update
                BEFORE UPDATE ON request_draft_items
                FOR EACH ROW
                BEGIN
                    IF NOT EXISTS (
                        SELECT 1 FROM request_drafts
                        WHERE id = OLD.request_draft_id
                          AND status = 'EM_COMPOSICAO'
                    ) OR NOT EXISTS (
                        SELECT 1 FROM request_drafts
                        WHERE id = NEW.request_draft_id
                          AND status = 'EM_COMPOSICAO'
                    ) THEN
                        SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'Request draft is not composing';
                    END IF;
                END
                SQL);
        } elseif ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_draft_items_require_composing_insert
                BEFORE INSERT ON request_draft_items
                FOR EACH ROW
                WHEN NOT EXISTS (
                    SELECT 1 FROM request_drafts
                    WHERE id = NEW.request_draft_id
                      AND status = 'EM_COMPOSICAO'
                )
                BEGIN
                    SELECT RAISE(ABORT, 'Request draft is not composing');
                END
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_draft_items_require_composing_delete
                BEFORE DELETE ON request_draft_items
                FOR EACH ROW
                WHEN NOT EXISTS (
                    SELECT 1 FROM request_drafts
                    WHERE id = OLD.request_draft_id
                      AND status = 'EM_COMPOSICAO'
                )
                BEGIN
                    SELECT RAISE(ABORT, 'Request draft is not composing');
                END
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER request_draft_items_require_composing_update
                BEFORE UPDATE ON request_draft_items
                FOR EACH ROW
                WHEN NOT EXISTS (
                    SELECT 1 FROM request_drafts
                    WHERE id = OLD.request_draft_id
                      AND status = 'EM_COMPOSICAO'
                ) OR NOT EXISTS (
                    SELECT 1 FROM request_drafts
                    WHERE id = NEW.request_draft_id
                      AND status = 'EM_COMPOSICAO'
                )
                BEGIN
                    SELECT RAISE(ABORT, 'Request draft is not composing');
                END
                SQL);
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS request_draft_items_require_composing_insert');
        DB::unprepared('DROP TRIGGER IF EXISTS request_draft_items_require_composing_delete');
        DB::unprepared('DROP TRIGGER IF EXISTS request_draft_items_require_composing_update');
        Schema::dropIfExists('request_draft_items');
    }
};
