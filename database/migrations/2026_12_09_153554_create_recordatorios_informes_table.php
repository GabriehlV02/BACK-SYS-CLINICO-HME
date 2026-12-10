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
        Schema::create('recordatorios_informes', function (Blueprint $table): void {
            $table->id();
            $table->uuid('estudio_id')->unique();
            $table->uuid('medico_id');
            $table->uuid('destinatario_id')->index();
            $table->uuid('enviado_por');
            $table->unsignedInteger('envios')->default(1);
            $table->timestamps();
            $table->foreign('estudio_id')->references('id')->on('estudios')->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('recordatorios_informes');
    }
};
