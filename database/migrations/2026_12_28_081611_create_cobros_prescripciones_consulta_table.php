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
        Schema::connection('usuarios')->create('cobros_prescripciones_consulta', function (Blueprint $table): void {
            $table->string('prescripcion_id', 64)->primary();
            $table->foreignUuid('venta_id')->constrained('carritos_venta')->restrictOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::connection('usuarios')->dropIfExists('cobros_prescripciones_consulta');
    }
};
