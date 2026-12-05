<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('solicitudes_estudios_emergencia', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('emergencia_id')->constrained('emergencias')->restrictOnDelete();
            $table->uuid('orden_id')->unique();
            $table->string('area', 20);
            $table->string('estado', 20)->default('pendiente');
            $table->string('titulo', 200);
            $table->text('indicaciones')->nullable();
            $table->json('estudios');
            $table->uuid('solicitante_id')->nullable();
            $table->string('solicitante', 200);
            $table->uuid('recibida_por')->nullable();
            $table->timestamp('recibida_en')->nullable();
            $table->timestamps();
            $table->index(['area', 'estado', 'created_at']);
        });
        DB::table('emergencias')->whereIn('atencion_id', DB::table('atenciones')->whereNull('finalizada_en')->select('id'))
            ->select(['id', 'datos_ingreso', 'created_at'])->chunkById(100, function ($emergencias): void {
                foreach ($emergencias as $emergencia) {
                    $ingreso = json_decode($emergencia->datos_ingreso ?? '{}', true) ?: [];
                    foreach ($ingreso['ordenes'] ?? [] as $orden) {
                        if (! in_array($orden['tipo'] ?? '', ['laboratorio', 'imagenologia'], true) || ($orden['estado'] ?? '') !== 'pendiente' || ! Str::isUuid($orden['id'] ?? '')) {
                            continue;
                        }
                        DB::table('solicitudes_estudios_emergencia')->insertOrIgnore([
                            'id' => $orden['id'], 'orden_id' => $orden['id'], 'emergencia_id' => $emergencia->id, 'area' => $orden['tipo'], 'estado' => 'pendiente',
                            'titulo' => mb_substr($orden['titulo'] ?? 'Solicitud de estudio', 0, 200), 'indicaciones' => $orden['indicaciones'] ?? '',
                            'estudios' => json_encode($orden['estudios'] ?? [['nombre' => $orden['titulo'] ?? 'Estudio solicitado']], JSON_THROW_ON_ERROR),
                            'solicitante_id' => Str::isUuid($orden['autorId'] ?? '') ? $orden['autorId'] : null,
                            'solicitante' => mb_substr($orden['usuario'] ?? 'Profesional de turno', 0, 200), 'created_at' => $emergencia->created_at ?? now(), 'updated_at' => now(),
                        ]);
                    }
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('solicitudes_estudios_emergencia');
    }
};
