<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'usuarios';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::connection('usuarios')->hasTable('existencias_lote') || ! Schema::connection('usuarios')->hasTable('usuarios_sistema')) {
            return;
        }
        Schema::connection('usuarios')->create('ajustes_existencias_farmacia', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('existencia_id')->constrained('existencias_lote')->restrictOnDelete();
            $table->foreignUuid('usuario_id')->constrained('usuarios_sistema')->restrictOnDelete();
            $table->decimal('cantidad_anterior', 18, 3);
            $table->decimal('cantidad_nueva', 18, 3);
            $table->timestamps();
            $table->index(['existencia_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::connection('usuarios')->dropIfExists('ajustes_existencias_farmacia');
    }
};
