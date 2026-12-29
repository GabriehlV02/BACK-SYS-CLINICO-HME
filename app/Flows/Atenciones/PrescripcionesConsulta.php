<?php

namespace App\Flows\Atenciones;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class PrescripcionesConsulta
{
    /** @param array<string, mixed> $contenido */
    public function registrar(object $cita, array $contenido): void
    {
        $documentos = $contenido['documentos']['ordenes'] ?? [];
        foreach ($contenido['documentos']['recetas'] ?? [] as $receta) {
            foreach ($receta['receta']['medicamentos'] ?? [] as $medicamento) {
                $documentos[] = ['tipo' => 'Medicamento', 'detalle' => $medicamento['nombre'], 'itemId' => $medicamento['catalogoId'] ?? '', 'cantidad' => ($medicamento['cantidad'] ?? null) ?: 1];
            }
        }
        $entradas = [];
        $tiposLaboratorio = null;
        foreach ($documentos as $documento) {
            if (! in_array($documento['tipo'] ?? '', ['Laboratorio', 'Imagenología', 'Medicamento'], true)) {
                continue;
            }
            foreach ($documento['estudios'] ?? [['id' => $documento['itemId'] ?? '', 'nombre' => $documento['detalle'] ?? '']] as $item) {
                $nombre = preg_replace('/ — Cada \d+ horas durante \d+ días$/u', '', $item['nombre']);
                $id = hash('sha256', $cita->id.'|'.$documento['tipo'].'|'.$nombre);
                $referencia = $item['id'] ?: null;
                if ($documento['tipo'] === 'Laboratorio' && $referencia && ! str_starts_with($referencia, 'servicio-')) {
                    $tiposLaboratorio ??= json_decode(DB::table('laboratorio_configuracion')->where('id', 1)->value('contenido') ?: '{}', true)['tipos'] ?? [];
                    $tipo = collect($tiposLaboratorio)->firstWhere('id', $referencia);
                    $referencia = $tipo['inventarioId'] ?? null;
                }
                $entradas[$id] = ['id' => $id, 'cita_id' => $cita->id, 'paciente_id' => $cita->paciente_id,
                    'tipo' => $documento['tipo'], 'nombre' => $nombre, 'item_ref' => $referencia,
                    'cantidad' => $documento['cantidad'] ?? 1, 'indicaciones' => $documento['detalle'] ?? '', 'activa' => true, 'updated_at' => now()];
            }
        }
        Validator::make(['items' => array_values($entradas)], ['items' => 'array|max:100', 'items.*.nombre' => 'required|string|max:180', 'items.*.item_ref' => 'nullable|string|max:100', 'items.*.cantidad' => 'integer|min:1|max:100000', 'items.*.indicaciones' => 'string|max:3000'])->validate();
        foreach ($entradas as $id => $entrada) {
            $anterior = DB::table('prescripciones_consulta')->where('id', $id)->first();
            if ($anterior) {
                abort_unless($anterior->item_ref === $entrada['item_ref'] && (int) $anterior->cantidad === (int) $entrada['cantidad'], 409, 'La prescripción ya fue registrada con otra cantidad o artículo.');
                DB::table('prescripciones_consulta')->where('id', $id)->update(['activa' => true, 'updated_at' => now()]);
            } else {
                DB::table('prescripciones_consulta')->insert([...$entrada, 'created_at' => now()]);
            }
        }
        DB::table('prescripciones_consulta')->where('cita_id', $cita->id)->whereNotIn('id', array_keys($entradas))->update(['activa' => false, 'updated_at' => now()]);
    }

    /** @return list<array<string, mixed>> */
    public function historial(string $pacienteId, Connection $contable): array
    {
        $ordenes = DB::table('prescripciones_consulta as p')->join('citas as c', 'c.id', '=', 'p.cita_id')->where('p.paciente_id', $pacienteId)->where('p.activa', true)->orderByDesc('p.created_at')->get(['p.*', 'c.doctor']);
        if ($ordenes->isEmpty()) {
            return [];
        }
        $cobros = $contable->table('cobros_prescripciones_consulta as cp')->join('carritos_venta as v', 'v.id', '=', 'cp.venta_id')->whereIn('cp.prescripcion_id', $ordenes->pluck('id'))->get(['cp.prescripcion_id', 'v.estado', 'v.codigo'])->keyBy('prescripcion_id');

        return $ordenes->map(fn (object $orden): array => [...(array) $orden, 'estado' => isset($cobros[$orden->id]) ? ($cobros[$orden->id]->estado === 'COMPLETADA' ? 'Pagado' : 'Anulado') : 'No pagado', 'venta' => $cobros[$orden->id]->codigo ?? null])->all();
    }

    /** @param array<string, mixed> $linea */
    public function verificarCobro(array $linea, string $pacienteId): object
    {
        $orden = DB::table('prescripciones_consulta')->where('id', $linea['prescripcion_id'])->where('paciente_id', $pacienteId)->where('activa', true)->lockForUpdate()->first();
        abort_unless($orden, 422, 'La prescripción no corresponde al paciente o fue retirada.');
        $referencia = isset($linea['servicio_id']) ? 'servicio-'.$linea['servicio_id'] : 'item-'.$linea['item_id'];
        abort_unless($orden->item_ref === $referencia && (int) $orden->cantidad === (int) $linea['cantidad'], 422, 'El artículo y la cantidad deben coincidir con la prescripción.');

        return $orden;
    }
}
