<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('laboratorio_configuracion', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->json('contenido');
            $table->unsignedInteger('revision')->default(0);
            $table->timestamps();
        });
        DB::table('laboratorio_configuracion')->insert([
            'id' => 1, 'contenido' => json_encode(['categorias' => [], 'tipos' => []]),
            'revision' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        Schema::create('laboratorio_solicitudes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('ci', 80);
            $table->string('consulta_id', 180);
            $table->string('origen', 30);
            $table->string('estado', 30);
            $table->json('contenido');
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            $table->index(['ci', 'created_at']);
            $table->index(['consulta_id', 'origen', 'estado']);
        });
        Schema::create('laboratorio_almacen', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->json('contenido');
            $table->unsignedInteger('revision')->default(0);
            $table->timestamps();
        });
        DB::table('laboratorio_almacen')->insert([
            'id' => 1, 'contenido' => json_encode(['equipos' => [], 'insumos' => [], 'asociaciones' => [], 'solicitudesStock' => []]),
            'revision' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('laboratorio_solicitudes');
        Schema::dropIfExists('laboratorio_configuracion');
        Schema::dropIfExists('laboratorio_almacen');
    }
};
