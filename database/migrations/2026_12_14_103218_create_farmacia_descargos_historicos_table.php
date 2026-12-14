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
        Schema::create('farmacia_descargos_historicos', function (Blueprint $table): void {
            $table->string('id', 255)->primary();
            $table->string('estado', 20);
            $table->timestamp('fecha_estado')->nullable()->index();
            $table->json('registro');
            $table->uuid('importado_por');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('farmacia_descargos_historicos');
    }
};
