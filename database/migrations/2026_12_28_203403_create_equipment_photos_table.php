
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Criar a tabela de fotografias dos equipamentos.
     */
    public function up(): void
    {
        Schema::create('equipment_photos', function (Blueprint $table) {
            $table->id();

            // Equipamento ao qual a fotografia pertence.
            $table->foreignId('equipment_id')
                ->constrained('equipments')
                ->cascadeOnDelete();

            // Localização do ficheiro no armazenamento.
            $table->string('path', 500);

            // Disco de armazenamento utilizado.
            $table->string('disk', 50)->default('public');

            // Tipo MIME da imagem.
            $table->string('mime_type', 100);

            // Tamanho do ficheiro em bytes.
            $table->unsignedBigInteger('size');

            $table->timestamps();

            $table->index('equipment_id');
        });
    }

    /**
     * Remover a tabela de fotografias.
     */
    public function down(): void
    {
        Schema::dropIfExists('equipment_photos');
    }
};
