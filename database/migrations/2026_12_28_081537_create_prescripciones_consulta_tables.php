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
        Schema::create('prescripciones_consulta', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->foreignId('cita_id')->constrained('citas')->restrictOnDelete();
            $table->uuid('paciente_id')->index();
            $table->string('tipo', 30);
            $table->string('nombre', 180);
            $table->string('item_ref', 100)->nullable();
            $table->unsignedInteger('cantidad')->default(1);
            $table->text('indicaciones')->nullable();
            $table->boolean('activa')->default(true);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('prescripciones_consulta');
    }
};
