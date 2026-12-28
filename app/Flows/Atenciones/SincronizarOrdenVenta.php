<?php

namespace App\Flows\Atenciones;

use App\Flows\Laboratorio\OperacionLaboratorio;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class SincronizarOrdenVenta
{
    public function __construct(private OperacionLaboratorio $laboratorio) {}

    public function procesar(Connection $contable, string $ventaId): void
    {
        $pendientes = $contable->table('ventas_clinicas_ordenes as o')
            ->join('carrito_venta_detalles as d', 'd.id', '=', 'o.venta_detalle_id')
            ->join('carritos_venta as v', 'v.id', '=', 'd.carrito_venta_id')
            ->where('v.id', $ventaId)->where('v.estado', 'COMPLETADA')
            ->whereNull('o.procesada_en')->orderBy('o.id')->get(['o.*', 'd.codigo_item']);

        foreach ($pendientes as $orden) {
            if ($orden->tipo === 'CONSULTA') {
                DB::transaction(function () use ($orden): void {
                    $cita = DB::table('citas')->where('id', $orden->cita_id)->lockForUpdate()->first();
                    if (! $cita || $cita->paciente_id !== $orden->paciente_id || ! in_array($cita->estado, ['por_confirmar', 'confirmada'], true)) {
                        throw new RuntimeException('La consulta cobrada no esta disponible para confirmar.');
                    }
                    if ($cita->estado === 'por_confirmar') {
                        DB::table('citas')->where('id', $cita->id)->update(['estado' => 'confirmada', 'updated_at' => now()]);
                    }
                }, 3);
                $contable->table('ventas_clinicas_ordenes')->where('id', $orden->id)->whereNull('procesada_en')->update(['procesada_en' => now(), 'updated_at' => now()]);

                continue;
            }
            if (! in_array($orden->tipo, ['RADIOGRAFIA', 'TOMOGRAFIA', 'ECOGRAFIA', 'ECOCARDIOGRAMA', 'LABORATORIO'], true)) {
                throw new RuntimeException('Tipo de estudio no admitido.');
            }
            DB::transaction(function () use ($orden, $contable, $ventaId): void {
                $ahora = now();
                DB::table('estudios')->insertOrIgnore([
                    'id' => (string) Str::uuid(), 'paciente_id' => $orden->paciente_id,
                    'codigo' => 'EST-'.strtoupper(substr(hash('sha256', $orden->venta_detalle_id.':'.$orden->unidad), 0, 32)),
                    'tipo' => $orden->tipo, 'nombre' => $orden->nombre, 'estado' => 'SOLICITADO',
                    'estado_detalle' => 'Cobrado en caja', 'solicitado_por' => 'Recepción', 'solicitado_en' => $ahora,
                    'venta_detalle_id' => $orden->venta_detalle_id, 'venta_detalle_unidad' => $orden->unidad,
                    'created_at' => $ahora, 'updated_at' => $ahora,
                ]);
                $estudio = DB::table('estudios')->where('venta_detalle_id', $orden->venta_detalle_id)->where('venta_detalle_unidad', $orden->unidad)->first();
                if (! $estudio) {
                    throw new RuntimeException('No se pudo registrar el estudio.');
                }
                DB::table('estudios_'.strtolower($orden->tipo))->insertOrIgnore([
                    'id' => (string) Str::uuid(), 'estudio_id' => $estudio->id,
                    'created_at' => $ahora, 'updated_at' => $ahora,
                ]);
                $prescripciones = $contable->table('cobros_prescripciones_consulta')->where('venta_id', $ventaId)->pluck('prescripcion_id');
                if ($orden->tipo === 'LABORATORIO' && $prescripciones->isNotEmpty()) {
                    $referencia = 'servicio-'.(int) substr($orden->codigo_item, 4);
                    $prescripcion = DB::table('prescripciones_consulta')->whereIn('id', $prescripciones)->where('item_ref', $referencia)->first();
                    if ($prescripcion) {
                        $paciente = DB::table('pacientes')->where('id', $orden->paciente_id)->first();
                        $cita = DB::table('citas')->where('id', $prescripcion->cita_id)->first();
                        $this->laboratorio->crear(['id' => $estudio->id, 'pacienteId' => $paciente->id,
                            'paciente' => trim($paciente->nombres.' '.$paciente->apellido_paterno.' '.$paciente->apellido_materno),
                            'ci' => $paciente->ci, 'medico' => $cita->doctor, 'profesionalId' => $cita->profesional_id,
                            'consultaId' => (string) $prescripcion->cita_id, 'origen' => 'ambulatorio', 'procedencia' => 'recepcion',
                            'estudios' => [['id' => $referencia, 'nombre' => $orden->nombre]],
                        ], $cita->doctor);
                    }
                }
            }, 3);
            $contable->table('ventas_clinicas_ordenes')->where('id', $orden->id)->whereNull('procesada_en')->update(['procesada_en' => now(), 'updated_at' => now()]);
        }
    }
}
