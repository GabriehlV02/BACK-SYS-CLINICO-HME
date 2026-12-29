<?php

namespace App\Http\Controllers;

use App\Flows\Laboratorio\OperacionLaboratorio;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SolicitudesLaboratorioController extends Controller
{
    /** @param array<string, mixed> $orden
     * @return array<string, mixed>
     */
    private function visible(Request $request, array $orden): array
    {
        unset($orden['versionesAnteriores']);
        if (! $request->attributes->get('laboratorioCompleto')) {
            unset($orden['historial'], $orden['recursos']);
        }
        if ($request->attributes->get('laboratorioCompleto') || ($request->attributes->get('laboratorioClinico') && $orden['estado'] === 'completado')) {
            return $orden;
        }
        $orden = collect($orden)->only(['id', 'ci', 'pacienteId', 'paciente', 'medico', 'profesionalId', 'consultaId', 'origen', 'procedencia', 'prioridad', 'solicitadoPor', 'fecha', 'actualizadoEn', 'estado', 'revision', 'estudios'])->all();
        $orden['estudios'] = array_map(fn (array $estudio): array => ['id' => $estudio['id'], 'nombre' => $estudio['nombre'], 'resultados' => []], $orden['estudios']);

        return $orden;
    }

    public function index(Request $request, OperacionLaboratorio $operacion): JsonResponse
    {
        $d = $request->validate(['pacienteId' => 'sometimes|uuid', 'ci' => 'sometimes|string|max:80', 'origen' => 'sometimes|in:ambulatorio,internacion', 'desde' => 'sometimes|date_format:Y-m-d H:i:s', 'pagina' => 'sometimes|integer|min:1']);
        $q = DB::table('laboratorio_solicitudes');
        if (isset($d['pacienteId'])) {
            $persona = DB::table('pacientes')->where('id', $d['pacienteId'])->first() ?? abort(404);
            $unico = trim($persona->ci ?? '') !== '' && DB::table('pacientes')->where('ci', $persona->ci)->count() === 1;
            $q->where(function (Builder $consulta) use ($persona, $unico): void {
                $consulta->where('contenido->pacienteId', $persona->id);
                if ($unico) {
                    $consulta->orWhere(function (Builder $historico) use ($persona): void {
                        $historico->where('ci', $persona->ci)->where(function (Builder $vinculo): void {
                            $vinculo->whereNull('contenido->pacienteId')->orWhere('contenido->pacienteId', '');
                        });
                    });
                }
            });
        }
        if (isset($d['ci'])) {
            $q->where('ci', $d['ci']);
        }
        if (isset($d['origen'])) {
            $q->where('origen', $d['origen']);
        }
        $corte = now()->subSeconds(5)->format('Y-m-d H:i:s');
        if (isset($d['desde'])) {
            $q->where('updated_at', '>=', $d['desde']);
        }
        $filas = $q->orderByDesc('created_at')->orderBy('id')->paginate(200, ['*'], 'pagina');

        return response()->json(['data' => $filas->getCollection()->map(fn (object $fila): array => $this->visible($request, $operacion->leerFila($fila))), 'corte' => $corte, 'ultimaPagina' => $filas->lastPage()]);
    }

    public function show(Request $request, string $solicitud, OperacionLaboratorio $operacion): JsonResponse
    {
        $fila = DB::table('laboratorio_solicitudes')->where('id', $solicitud)->first();
        abort_unless($fila, 404);

        return response()->json(['data' => $this->visible($request, $operacion->leerFila($fila))]);
    }

    public function store(Request $request, OperacionLaboratorio $operacion): JsonResponse
    {
        return response()->json(['data' => $this->visible($request, $operacion->crear($request->all(), $this->responsable($request)))], 201);
    }

    public function revisar(Request $request, string $solicitud, OperacionLaboratorio $operacion): JsonResponse
    {
        $datos = $request->validate([
            'accion' => 'required|in:corregir,anular,rechazar_muestra',
            'motivo' => 'required|string|min:5|max:1000',
            'revision' => 'required|integer|min:1',
        ]);

        return DB::transaction(function () use ($request, $solicitud, $datos, $operacion): JsonResponse {
            $fila = DB::table('laboratorio_solicitudes')->where('id', $solicitud)->lockForUpdate()->first() ?? abort(404);
            $orden = $operacion->leerFila($fila);
            abort_unless($orden['revision'] === $datos['revision'], 409, 'Recarga la orden antes de continuar.');
            $accion = $datos['accion'];
            abort_if($orden['estado'] === 'anulado', 422, 'La orden ya está anulada.');
            if ($accion === 'corregir') {
                abort_unless($orden['estado'] === 'completado', 422, 'Solo se puede corregir un informe finalizado.');
            }
            if ($accion === 'rechazar_muestra') {
                abort_unless($orden['estado'] === 'en_proceso' && isset($orden['tomaMuestra']), 422, 'Se requiere una muestra en proceso.');
            }
            $orden['versionesAnteriores'][] = collect($orden)->except(['versionesAnteriores', 'historial'])->all();
            $orden['historial'][] = [...$datos, 'usuarioId' => $request->user()->id, 'responsable' => $this->responsable($request), 'fecha' => now()->toISOString()];
            $orden['estado'] = match ($accion) {
                'anular' => 'anulado',
                'corregir' => 'en_proceso',
                'rechazar_muestra' => 'pendiente',
            };
            unset($orden['finalizadoEn']);
            if ($accion === 'rechazar_muestra') {
                unset($orden['tomaMuestra'], $orden['fechaResultado'], $orden['registradoPor']);
                $orden['observacion'] = '';
                foreach ($orden['estudios'] as &$estudio) {
                    foreach ($estudio['resultados'] as &$resultado) {
                        $resultado['valor'] = '';
                    }
                    unset($resultado);
                }
                unset($estudio);
            }
            $orden['actualizadoEn'] = now()->toISOString();
            $orden['revision']++;
            DB::table('laboratorio_solicitudes')->where('id', $solicitud)->update([
                'contenido' => json_encode($orden, JSON_THROW_ON_ERROR), 'estado' => $orden['estado'],
                'revision' => $orden['revision'], 'updated_at' => now(),
            ]);

            return response()->json(['data' => $this->visible($request, $orden)]);
        });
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
            'lote' => 'nullable|string|max:100', 'vencimiento' => 'nullable|date_format:Y-m-d|after_or_equal:today',
            'cantidad' => 'required_with:insumoId|nullable|numeric|gt:0|max:100000']);

        return DB::transaction(function () use ($request, $solicitud, $operacion, $d): JsonResponse {
            $tecnico = DB::table('laboratorio_almacen')->where('id', 1)->lockForUpdate()->first();
            $almacen = json_decode($tecnico->contenido, true, 512, JSON_THROW_ON_ERROR);
            $fila = DB::table('laboratorio_solicitudes')->where('id', $solicitud)->lockForUpdate()->first();
            abort_unless($fila, 404);
            $orden = $operacion->leerFila($fila);
            $previo = collect($orden['recursos'] ?? [])->firstWhere('id', $d['id']);
            if ($previo) {
                abort_unless(($previo['equipo']['id'] ?? null) === ($d['equipoId'] ?? null)
                    && ($previo['insumo']['id'] ?? null) === ($d['insumoId'] ?? null)
                    && ($previo['lote'] ?? null) === ($d['lote'] ?? null)
                    && ($previo['vencimiento'] ?? null) === ($d['vencimiento'] ?? null)
                    && (empty($d['insumoId']) || (float) $previo['cantidad'] === (float) $d['cantidad']), 409, 'El consumo ya se registró con otros datos.');

                return response()->json(['data' => $this->visible($request, $orden)]);
            }
            abort_unless($orden['revision'] === $d['revision'], 409, 'La orden cambió. Recarga antes de registrar el uso.');
            abort_if($orden['estado'] === 'anulado', 422, 'La orden fue anulada.');
            $equipo = empty($d['equipoId']) ? null : collect($almacen['equipos'])->firstWhere('id', $d['equipoId']);
            $insumo = empty($d['insumoId']) ? null : collect($almacen['insumos'])->firstWhere('id', $d['insumoId']);
            abort_if((! empty($d['equipoId']) && ! $equipo) || (! empty($d['insumoId']) && ! $insumo), 422, 'Selecciona recursos registrados en Laboratorio.');
            $fecha = now()->toISOString();
            if ($equipo && $insumo) {
                $asociaciones = collect($almacen['asociaciones'] ?? [])->where('equipoId', $equipo['id']);
                abort_if($asociaciones->isNotEmpty() && ! $asociaciones->contains('insumoId', $insumo['id']), 422, 'El insumo no corresponde al equipo.');
            }
            $orden['recursos'][] = ['id' => $d['id'], 'lote' => $insumo ? ($d['lote'] ?? null) : null, 'vencimiento' => $insumo ? ($d['vencimiento'] ?? null) : null, 'equipo' => $equipo, 'insumo' => $insumo, 'cantidad' => $insumo ? (float) $d['cantidad'] : null, 'fecha' => $fecha, 'registradoPor' => $this->responsable($request)];
            $orden['revision']++;
            $orden['actualizadoEn'] = $fecha;
            DB::table('laboratorio_solicitudes')->where('id', $solicitud)->update(['contenido' => json_encode($orden, JSON_THROW_ON_ERROR), 'revision' => $orden['revision'], 'updated_at' => now()]);

            return response()->json(['data' => $this->visible($request, $orden)]);
        });
    }

    private function responsable(Request $request): string
    {
        $usuario = $request->user();

        return trim(($usuario->nombres ?? $usuario->name ?? '').' '.($usuario->apellidos ?? '')) ?: (string) $usuario->id;
    }
}
