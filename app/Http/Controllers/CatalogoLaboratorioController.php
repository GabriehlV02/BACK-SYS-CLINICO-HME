<?php

namespace App\Http\Controllers;

use App\Flows\Laboratorio\OperacionLaboratorio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CatalogoLaboratorioController extends Controller
{
    public function index(OperacionLaboratorio $operacion): JsonResponse
    {
        return response()->json(['data' => $operacion->catalogo()]);
    }

    public function update(Request $request, OperacionLaboratorio $operacion): JsonResponse
    {
        $control = $request->validate(['revision' => 'required|integer|min:0']);
        $datos = $operacion->validarCatalogo($request->only(['categorias', 'tipos']));

        return DB::transaction(function () use ($operacion, $datos, $control): JsonResponse {
            $actual = $operacion->catalogo(true);
            abort_unless($actual['revision'] === $control['revision'], 409, 'La configuración cambió en otra PC. Recarga antes de guardar.');
            $revision = $actual['revision'] + 1;
            DB::table('laboratorio_configuracion')->where('id', 1)->update(['contenido' => json_encode($datos, JSON_THROW_ON_ERROR), 'revision' => $revision, 'updated_at' => now()]);

            return response()->json(['data' => [...$datos, 'revision' => $revision]]);
        });
    }

    public function almacen(): JsonResponse
    {
        $fila = DB::table('laboratorio_almacen')->where('id', 1)->first();

        return response()->json(['data' => [...json_decode($fila->contenido, true, 512, JSON_THROW_ON_ERROR), 'revision' => (int) $fila->revision]]);
    }

    public function guardarAlmacen(Request $request): JsonResponse
    {
        $d = $request->validate([
            'revision' => 'required|integer|min:0', 'equipos' => 'present|array|max:1000',
            'equipos.*' => 'array:id,nombre,codigo', 'equipos.*.id' => 'required|uuid|distinct',
            'equipos.*.nombre' => 'required|string|max:180', 'equipos.*.codigo' => 'required|string|max:100',
            'insumos' => 'present|array|max:1000', 'insumos.*' => 'array:id,nombre,unidad',
            'insumos.*.id' => 'required|uuid|distinct', 'insumos.*.nombre' => 'required|string|max:180', 'insumos.*.unidad' => 'required|string|max:80',
            'asociaciones' => 'present|array|max:5000', 'asociaciones.*' => 'array:equipoId,insumoId',
            'asociaciones.*.equipoId' => 'required|uuid', 'asociaciones.*.insumoId' => 'required|uuid',
        ]);
        foreach ($d['asociaciones'] as $a) {
            abort_unless(in_array($a['equipoId'], array_column($d['equipos'], 'id'), true) && in_array($a['insumoId'], array_column($d['insumos'], 'id'), true), 422, 'La asociación requiere un equipo y un insumo registrados.');
        }

        return DB::transaction(function () use ($d): JsonResponse {
            $fila = DB::table('laboratorio_almacen')->where('id', 1)->lockForUpdate()->first();
            abort_unless((int) $fila->revision === $d['revision'], 409, 'El almacén cambió en otra PC. Recarga antes de guardar.');
            $contenido = json_decode($fila->contenido, true, 512, JSON_THROW_ON_ERROR);
            $nuevo = [...$contenido, ...$d, 'revision' => $d['revision'] + 1];
            DB::table('laboratorio_almacen')->where('id', 1)->update(['contenido' => json_encode($nuevo, JSON_THROW_ON_ERROR), 'revision' => $nuevo['revision'], 'updated_at' => now()]);

            return response()->json(['data' => $nuevo]);
        });
    }

    public function solicitarStock(Request $request): JsonResponse
    {
        $d = $request->validate(['id' => 'required|uuid', 'items' => 'required|array|min:1|max:100', 'items.*' => 'array:id,nombre,codigo,unidad,cantidad',
            'items.*.id' => 'required|string|max:100|distinct', 'items.*.nombre' => 'required|string|max:180',
            'items.*.codigo' => 'required|string|max:100', 'items.*.unidad' => 'required|string|max:80', 'items.*.cantidad' => 'required|integer|min:1|max:100000']);

        return DB::transaction(function () use ($request, $d): JsonResponse {
            $fila = DB::table('laboratorio_almacen')->where('id', 1)->lockForUpdate()->first();
            $contenido = json_decode($fila->contenido, true, 512, JSON_THROW_ON_ERROR);
            if (! collect($contenido['solicitudesStock'])->contains('id', $d['id'])) {
                foreach ($d['items'] as &$item) {
                    $insumo = collect($contenido['insumos'])->firstWhere('id', $item['id']);
                    abort_unless($insumo, 422, 'Selecciona insumos registrados en Laboratorio.');
                    $item['nombre'] = $insumo['nombre'];
                    $item['unidad'] = $insumo['unidad'];
                }
                unset($item);
                $contenido['solicitudesStock'][] = [...$d, 'fecha' => now()->toISOString(), 'registradoPor' => $request->user()->id];
                DB::table('laboratorio_almacen')->where('id', 1)->update(['contenido' => json_encode($contenido, JSON_THROW_ON_ERROR), 'revision' => $fila->revision + 1, 'updated_at' => now()]);
            }

            return response()->json(['data' => $d], 201);
        });
    }
}
