<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::connection('usuarios')->create('cocina_cuentas', function (Blueprint $table): void {
            $table->uuid('venta_id')->primary();
            $table->foreign('venta_id')->references('id')->on('carritos_venta')->restrictOnDelete();
            $table->foreignUuid('usuario_id')->constrained('usuarios_sistema')->restrictOnDelete();
            $table->string('nombre_personal', 220);
            $table->decimal('monto', 12, 2);
            $table->decimal('saldo', 12, 2);
            $table->timestamps();
            $table->index(['usuario_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::connection('usuarios')->dropIfExists('cocina_cuentas');
    }
};
