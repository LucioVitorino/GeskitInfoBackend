
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();

            $table->string('full_name');
            $table->string('email')->unique();
            $table->string('password_hash');

            $table->foreignId('department_id')
                ->constrained('departments');

            $table->foreignId('role_id')
                ->constrained('user_roles');

            $table->boolean('is_master_technician')->default(false);
            $table->unsignedTinyInteger('failed_login_attempts')->default(0);
            $table->boolean('login_blocked')->default(false);
            $table->string('status')->default('ACTIVO');

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
