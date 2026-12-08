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
        Schema::create('internaciones_compartidas', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('emergencia_id')->unique()->constrained('emergencias')->restrictOnDelete();
            $table->string('ci_activo', 100)->nullable()->unique();
            $table->string('cama_activa', 255)->nullable()->unique();
            $table->string('reserva_activa', 255)->nullable()->unique();
            $table->unsignedInteger('revision')->default(1);
            $table->json('datos');
            $table->uuid('creado_por')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('internaciones_compartidas');
    }
};
