<?php

namespace App\Http\Controllers;

use App\Flows\Autenticacion\AccesoCompartido;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FarmaciaDescargosController extends Controller
{
    public function __construct(private AccesoCompartido $acceso) {}

    private function autorizar(Request $request): void
    {
        if (! $this->acceso->esAdministrador($request->user()->id)) {
            $this->acceso->exigir($request->user()->id, 'FARMACIA_GESTIONAR');
        }
    }

    public function index(Request $request): JsonResponse
    {
        $this->autorizar($request);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $pagina = DB::table('farmacia_descargos_historicos')->orderByDesc('created_at')->orderBy('id')->paginate(50);
        $pagina->through(fn (object $fila): array => json_decode($fila->registro, true, 512, JSON_THROW_ON_ERROR));

        return response()->json($pagina)->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $this->autorizar($request);
        $datos = $request->validate([
            'registros' => ['required', 'array', 'min:1', 'max:50'],
            'registros.*' => ['required', 'array:id,codigo,estado,paciente,ci,medico,fecha,responsable,fechaEstado,medicamentos'],
            'registros.*.id' => ['required', 'string', 'max:255', 'distinct:strict'],
            'registros.*.codigo' => ['required', 'string', 'max:1000'],
            'registros.*.estado' => ['required', Rule::in(['recibido', 'anulado'])],
            'registros.*.paciente' => ['required', 'string', 'max:350'],
            'registros.*.ci' => ['present', 'nullable', 'string', 'max:100'],
            'registros.*.medico' => ['present', 'nullable', 'string', 'max:350'],
            'registros.*.fecha' => ['present', 'nullable', 'string', 'max:100'],
            'registros.*.responsable' => ['present', 'nullable', 'string', 'max:350'],
            'registros.*.fechaEstado' => ['present', 'nullable', 'date', 'before_or_equal:now'],
            'registros.*.medicamentos' => ['required', 'array', 'min:1', 'max:200'],
            'registros.*.medicamentos.*' => ['required', 'array:id,nombre,codigo,cantidad,dosis,frecuencia,via'],
            'registros.*.medicamentos.*.id' => ['required', 'string', 'max:255'],
            'registros.*.medicamentos.*.nombre' => ['required', 'string', 'max:350'],
            'registros.*.medicamentos.*.codigo' => ['present', 'nullable', 'string', 'max:100'],
            'registros.*.medicamentos.*.cantidad' => ['present', 'nullable', 'string', 'max:100'],
            'registros.*.medicamentos.*.dosis' => ['present', 'nullable', 'string', 'max:350'],
            'registros.*.medicamentos.*.frecuencia' => ['present', 'nullable', 'string', 'max:350'],
            'registros.*.medicamentos.*.via' => ['present', 'nullable', 'string', 'max:100'],
        ]);
        $resultado = DB::transaction(function () use ($datos, $request): array {
            $importados = 0;
            $existentes = 0;
            $conflictos = [];
            foreach ($datos['registros'] as $registro) {
                $insertado = DB::table('farmacia_descargos_historicos')->insertOrIgnore([
                    'id' => $registro['id'], 'estado' => $registro['estado'],
                    'fecha_estado' => $registro['fechaEstado'] ? Carbon::parse($registro['fechaEstado'])->setTimezone(config('app.timezone')) : null,
                    'registro' => json_encode($registro, JSON_THROW_ON_ERROR),
                    'importado_por' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($insertado) {
                    $importados++;
                } else {
                    $anterior = DB::table('farmacia_descargos_historicos')->where('id', $registro['id'])->first();
                    if ($anterior && json_decode($anterior->registro, true, 512, JSON_THROW_ON_ERROR) == $registro) {
                        $existentes++;
                    } else {
                        $conflictos[] = $registro['id'];
                    }
                }
            }

            return compact('importados', 'existentes', 'conflictos');
        }, 3);

        return response()->json($resultado)->header('Cache-Control', 'private, no-store');
    }

    public function reporte(Request $request): JsonResponse
    {
        $this->autorizar($request);
        $datos = $request->validate([
            'fecha_desde' => ['required', 'date_format:Y-m-d'],
            'fecha_hasta' => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_desde'],
        ]);
        $inicio = Carbon::parse($datos['fecha_desde'], 'America/La_Paz')->startOfDay();
        $fin = Carbon::parse($datos['fecha_hasta'], 'America/La_Paz')->endOfDay();
        abort_if($inicio->diffInDays($fin) > 366, 422, 'Consulta un período de hasta un año.');
        $limites = [$inicio->copy()->setTimezone(config('app.timezone')), $fin->copy()->setTimezone(config('app.timezone'))];
        $filas = [];
        $pedidos = $this->acceso->conexion()->table('clinico_solicitudes_insumos as s')
            ->leftJoin('usuarios_sistema as u', 'u.id', '=', 's.dispensado_por')
            ->where('s.estado', 'dispensada')->whereBetween('s.dispensado_en', $limites)
            ->orderBy('s.id')->get(['s.id', 's.detalles', 's.pacientes', 's.dispensado_en', 'u.nombres', 'u.apellidos']);
        foreach ($pedidos as $pedido) {
            foreach (json_decode($pedido->detalles, true, 512, JSON_THROW_ON_ERROR) as $indice => $detalle) {
                $filas[] = [
                    'id' => 'solicitud:'.$pedido->id.':'.$indice,
                    'fecha' => Carbon::parse($pedido->dispensado_en, config('app.timezone'))->toIso8601String(),
                    'nombre' => $detalle['nombre'], 'codigo' => $detalle['codigo'] ?? '', 'cantidad' => (string) $detalle['cantidad'],
                    'paciente' => implode(', ', json_decode($pedido->pacientes ?: '[]', true, 512, JSON_THROW_ON_ERROR)),
                    'responsable' => trim(($pedido->nombres ?? '').' '.($pedido->apellidos ?? '')) ?: 'Sin registro', 'origen' => 'solicitud',
                ];
            }
        }
        $historicos = DB::table('farmacia_descargos_historicos')->where('estado', 'recibido')->whereBetween('fecha_estado', $limites)->get();
        foreach ($historicos as $historico) {
            $registro = json_decode($historico->registro, true, 512, JSON_THROW_ON_ERROR);
            foreach ($registro['medicamentos'] as $indice => $medicamento) {
                $filas[] = [
                    'id' => 'historico:'.$historico->id.':'.$indice, 'fecha' => $registro['fechaEstado'],
                    'nombre' => $medicamento['nombre'], 'codigo' => $medicamento['codigo'] ?? '', 'cantidad' => $medicamento['cantidad'] ?? 'Sin registrar',
                    'paciente' => $registro['paciente'], 'responsable' => $registro['responsable'] ?: 'Sin registro', 'origen' => 'historico',
                ];
            }
        }

        return response()->json(['data' => collect($filas)->sortByDesc(fn (array $fila): int => Carbon::parse($fila['fecha'])->getTimestamp())->values()])->header('Cache-Control', 'private, no-store');
    }
}
