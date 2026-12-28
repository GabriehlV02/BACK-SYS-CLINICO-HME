<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('publicaciones_muro', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('titulo', 180);
            $table->text('descripcion')->nullable();
            $table->string('categoria', 30);
            $table->boolean('publicado')->default(false)->index();
            $table->string('archivo_ruta')->nullable();
            $table->string('archivo_mime', 100)->nullable();
            $table->string('archivo_nombre')->nullable();
            $table->uuid('creado_por');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('publicaciones_muro');
    }
};
