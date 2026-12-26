<?php

namespace App\Http\Controllers;

use App\Flows\Laboratorio\OperacionLaboratorio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SolicitudesLaboratorioController extends Controller
{
    public function index(Request $request, OperacionLaboratorio $operacion): JsonResponse
    {
        $d = $request->validate(['ci' => 'sometimes|string|max:80', 'origen' => 'sometimes|in:ambulatorio,internacion', 'pagina' => 'sometimes|integer|min:1']);
        $q = DB::table('laboratorio_solicitudes');
        if (isset($d['ci'])) {
            $q->where('ci', $d['ci']);
        }
        if (isset($d['origen'])) {
            $q->where('origen', $d['origen']);
        }
        $filas = $q->orderByDesc('created_at')->orderBy('id')->paginate(200, ['*'], 'pagina');

        return response()->json(['data' => $filas->getCollection()->map(fn (object $fila): array => $operacion->leerFila($fila)), 'ultimaPagina' => $filas->lastPage()]);
    }

    public function show(string $solicitud, OperacionLaboratorio $operacion): JsonResponse
    {
        $fila = DB::table('laboratorio_solicitudes')->where('id', $solicitud)->first();
        abort_unless($fila, 404);

        return response()->json(['data' => $operacion->leerFila($fila)]);
    }

    public function store(Request $request, OperacionLaboratorio $operacion): JsonResponse
    {
        return response()->json(['data' => $operacion->crear($request->all(), $this->responsable($request))], 201);
    }

    public function muestra(Request $request, string $solicitud, OperacionLaboratorio $operacion): JsonResponse
    {
        return response()->json(['data' => $operacion->modificar($solicitud, $request->all(), $this->responsable($request), true)]);
    }

    public function resultados(Request $request, string $solicitud, OperacionLaboratorio $operacion): JsonResponse
    {
        return response()->json(['data' => $operacion->modificar($solicitud, $request->all(), $this->responsable($request), false)]);
    }

    public function importar(Request $request, OperacionLaboratorio $operacion): JsonResponse
    {
        abort_if(strlen($request->getContent()) > 10000000, 413, 'La importación supera 10 MB.');

        return response()->json(['data' => $operacion->importar($request->all(), $this->responsable($request))]);
    }

    public function recursos(Request $request, string $solicitud, OperacionLaboratorio $operacion): JsonResponse
    {
        $d = $request->validate(['revision' => 'required|integer|min:1', 'id' => 'required|uuid',
            'equipoId' => 'required_without:insumoId|nullable|uuid', 'insumoId' => 'required_without:equipoId|nullable|uuid',
            'cantidad' => 'required_with:insumoId|nullable|numeric|gt:0|max:100000']);

        return DB::transaction(function () use ($request, $solicitud, $operacion, $d): JsonResponse {
            $tecnico = DB::table('laboratorio_almacen')->where('id', 1)->lockForUpdate()->first();
            $almacen = json_decode($tecnico->contenido, true, 512, JSON_THROW_ON_ERROR);
            $fila = DB::table('laboratorio_solicitudes')->where('id', $solicitud)->lockForUpdate()->first();
            abort_unless($fila, 404);
            $orden = $operacion->leerFila($fila);
            if (collect($orden['recursos'] ?? [])->contains('id', $d['id'])) {
                return response()->json(['data' => $orden]);
            }
            abort_unless($orden['revision'] === $d['revision'], 409, 'La orden cambió. Recarga antes de registrar el uso.');
            abort_if($orden['estado'] === 'anulado', 422, 'La orden fue anulada.');
            $equipo = empty($d['equipoId']) ? null : collect($almacen['equipos'])->firstWhere('id', $d['equipoId']);
            $insumo = empty($d['insumoId']) ? null : collect($almacen['insumos'])->firstWhere('id', $d['insumoId']);
            abort_if((! empty($d['equipoId']) && ! $equipo) || (! empty($d['insumoId']) && ! $insumo), 422, 'Selecciona recursos registrados en Laboratorio.');
            $fecha = now()->toISOString();
            $orden['recursos'][] = ['id' => $d['id'], 'equipo' => $equipo, 'insumo' => $insumo, 'cantidad' => $insumo ? (float) $d['cantidad'] : null, 'fecha' => $fecha, 'registradoPor' => $this->responsable($request)];
            $orden['revision']++;
            $orden['actualizadoEn'] = $fecha;
            DB::table('laboratorio_solicitudes')->where('id', $solicitud)->update(['contenido' => json_encode($orden, JSON_THROW_ON_ERROR), 'revision' => $orden['revision'], 'updated_at' => now()]);

            return response()->json(['data' => $orden]);
        });
    }

    private function responsable(Request $request): string
    {
        $usuario = $request->user();

        return trim(($usuario->nombres ?? $usuario->name ?? '').' '.($usuario->apellidos ?? '')) ?: (string) $usuario->id;
    }
}
