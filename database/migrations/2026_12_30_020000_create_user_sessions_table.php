<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();
        $binaryCollation = match ($driver) {
            'mysql' => 'utf8mb4_0900_bin',
            'sqlite' => 'BINARY',
            default => null,
        };

        if ($driver === 'sqlite') {
            // SQLite requires CHECK constraints to be part of CREATE TABLE.
            DB::statement(<<<'SQL'
                CREATE TABLE user_sessions (
                    id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                    user_id INTEGER NOT NULL,
                    device_id VARCHAR(128) COLLATE BINARY NOT NULL,
                    last_activity_at DATETIME NOT NULL,
                    expires_at DATETIME NOT NULL,
                    status VARCHAR(20) COLLATE BINARY NOT NULL DEFAULT 'ACTIVE',
                    revoked_at DATETIME NULL,
                    created_at DATETIME NULL,
                    updated_at DATETIME NULL,
                    CONSTRAINT user_sessions_user_id_foreign
                        FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
                    CONSTRAINT user_sessions_status_check
                        CHECK (status IN ('ACTIVE', 'EXPIRED', 'REVOKED')),
                    CONSTRAINT user_sessions_revocation_state_check
                        CHECK (
                            (status = 'REVOKED' AND revoked_at IS NOT NULL)
                            OR
                            (status IN ('ACTIVE', 'EXPIRED') AND revoked_at IS NULL)
                        )
                )
                SQL);

            Schema::table('user_sessions', function (Blueprint $table) {
                $table->index('device_id', 'user_sessions_device_index');
                $table->index(
                    ['user_id', 'device_id', 'status'],
                    'user_sessions_user_device_status_index'
                );
                $table->index(
                    ['user_id', 'status'],
                    'user_sessions_user_status_index'
                );
                $table->index(
                    ['status', 'expires_at'],
                    'user_sessions_status_expiry_index'
                );
                $table->index('expires_at', 'user_sessions_expires_at_index');
            });
        } else {
            Schema::create('user_sessions', function (Blueprint $table) use (
                $binaryCollation
            ) {
                $table->id();

                $table->foreignId('user_id')
                    ->constrained('users')
                    ->restrictOnDelete();

                // Treat the opaque installation identifier as an exact, case-sensitive value.
                $deviceId = $table->string('device_id', 128);
                $status = $table->string('status', 20)->default('ACTIVE');

                if ($binaryCollation !== null) {
                    $deviceId->collation($binaryCollation);
                    $status->collation($binaryCollation);
                }

                $table->timestamp('last_activity_at');
                $table->timestamp('expires_at');
                $table->timestamp('revoked_at')->nullable();
                $table->timestamps();

                $table->index('device_id', 'user_sessions_device_index');
                $table->index(
                    ['user_id', 'device_id', 'status'],
                    'user_sessions_user_device_status_index'
                );
                $table->index(
                    ['user_id', 'status'],
                    'user_sessions_user_status_index'
                );
                $table->index(
                    ['status', 'expires_at'],
                    'user_sessions_status_expiry_index'
                );
                $table->index('expires_at', 'user_sessions_expires_at_index');
            });

            DB::statement(<<<'SQL'
                ALTER TABLE user_sessions
                ADD CONSTRAINT user_sessions_status_check
                CHECK (status IN ('ACTIVE', 'EXPIRED', 'REVOKED')) ENFORCED,
                ADD CONSTRAINT user_sessions_revocation_state_check
                CHECK (
                    (status = 'REVOKED' AND revoked_at IS NOT NULL)
                    OR
                    (status IN ('ACTIVE', 'EXPIRED') AND revoked_at IS NULL)
                ) ENFORCED
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_sessions');
    }
};
