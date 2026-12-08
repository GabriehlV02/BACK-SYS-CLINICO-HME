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
        Schema::connection('usuarios')->create('preventas_clinicas', function (Blueprint $table): void {
            $table->foreignUuid('id')->primary()->constrained('carritos_venta')->restrictOnDelete();
            $table->uuid('solicitud_id')->unique();
            $table->uuid('ultima_solicitud_id')->nullable()->unique();
            $table->string('huella', 64);
            $table->json('datos');
            $table->unsignedInteger('revision')->default(1);
            $table->uuid('creado_por');
            $table->uuid('actualizado_por');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::connection('usuarios')->dropIfExists('preventas_clinicas');
    }
};
