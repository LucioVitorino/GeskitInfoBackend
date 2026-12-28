
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permissions', function (Blueprint $table) {
            $table->id();

            $table->string('name', 100)->unique();
            $table->text('description')->nullable();

            $table->timestamps();
        });

        Schema::create('user_permissions', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained('users');

            $table->foreignId('permission_id')
                ->constrained('permissions');

            $table->foreignId('granted_by_user_id')
                ->constrained('users');

            $table->foreignId('revoked_by_user_id')
                ->nullable()
                ->constrained('users');

            $table->string('status', 20)->default('ACTIVA');

            $table->timestamp('granted_at');
            $table->timestamp('revoked_at')->nullable();

            $table->timestamps();

            $table->unique(
                ['user_id', 'permission_id'],
                'user_permissions_user_permission_unique'
            );

            $table->index(
                ['permission_id', 'status'],
                'user_permissions_permission_status_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_permissions');
        Schema::dropIfExists('permissions');
    }
};
