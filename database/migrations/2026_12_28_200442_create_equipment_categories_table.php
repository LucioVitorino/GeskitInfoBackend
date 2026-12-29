
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Criar a tabela de equipamentos.
     */
    public function up(): void
    {
        Schema::create('equipments', function (Blueprint $table) {
            $table->id();

            // Código de inventário gerado pelo Backend.
            $table->string('code', 50)->unique();

            $table->string('name', 150);

            // Categoria à qual o equipamento pertence.
            $table->foreignId('category_id')
                ->constrained('equipment_categories')
                ->restrictOnDelete();

            $table->string('brand', 100)->nullable();

            $table->string('model', 100)->nullable();

            $table->text('description')->nullable();

            // Estado actual do equipamento.
            $table->string('status', 30)->default('DISPONIVEL');

            $table->timestamps();

            // Índices para filtros e consultas frequentes.
            $table->index('status');
            $table->index(['category_id', 'status']);
        });
    }

    /**
     * Remover a tabela de equipamentos.
     */
    public function down(): void
    {
        Schema::dropIfExists('equipments');
    }
};
