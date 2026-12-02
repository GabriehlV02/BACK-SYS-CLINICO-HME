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
        Schema::create('activos_emergencias', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 180);
            $table->unsignedInteger('cantidad');
            $table->string('marca', 120)->nullable()->index();
            $table->string('medidas', 180)->nullable();
            $table->string('codigo', 80)->unique();
            $table->unsignedInteger('piezas')->default(1);
            $table->text('observaciones')->nullable();
            $table->string('foto_path')->nullable();
            $table->uuid('registrado_por');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('activos_emergencias');
    }
};
