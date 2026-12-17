<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laboratorio_referencias', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->string('nombre', 150);
            $t->string('unidad', 80)->default('');
            $t->boolean('numerico');
            $t->text('referencia');
            $t->json('rango')->nullable();
            $t->boolean('activo')->default(true);
            $t->unsignedInteger('revision')->default(1);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laboratorio_referencias');
    }
};
