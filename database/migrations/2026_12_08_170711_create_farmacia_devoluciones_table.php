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
        Schema::connection('usuarios')->create('farmacia_devoluciones', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('huella', 64);
            $table->unsignedBigInteger('almacen_origen_id');
            $table->unsignedBigInteger('almacen_destino_id');
            $table->string('origen', 350);
            $table->string('destino', 350);
            $table->uuid('usuario_id');
            $table->string('responsable', 250);
            $table->string('motivo', 1000);
            $table->json('movimientos');
            $table->timestamps();
            $table->index(['almacen_origen_id', 'created_at']);
            $table->index(['almacen_destino_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::connection('usuarios')->dropIfExists('farmacia_devoluciones');
    }
};
