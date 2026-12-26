<?php

namespace App\Http\Controllers;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LaboratoriosPortalController extends Controller
{
    public function index(Request $request, ?string $paciente = null): JsonResponse
    {
        $token = (string) config('services.perfil_signos_token');
        abort_unless($token !== '' && hash_equals($token, (string) $request->bearerToken()), 401);
        $consulta = DB::table('laboratorio_solicitudes')->where('estado', 'completado');
        if ($paciente !== null) {
            $persona = DB::table('pacientes')->where('id', $paciente)->first() ?? abort(404);
            $ciUnico = trim($persona->ci ?? '') !== '' && DB::table('pacientes')->where('ci', $persona->ci)->count() === 1;
            $consulta->where(function (Builder $q) use ($paciente, $persona, $ciUnico): void {
                $q->where('contenido->pacienteId', $paciente);
                if ($ciUnico) {
                    $q->orWhere(function (Builder $porCi) use ($persona): void {
                        $porCi->where('ci', $persona->ci)->where(function (Builder $sinVinculo): void {
                            $sinVinculo->whereNull('contenido->pacienteId')->orWhere('contenido->pacienteId', '');
                        });
                    });
                }
            });
        }
        $datos = $consulta->orderByDesc('updated_at')->orderBy('id')->get()->map(function (object $fila): array {
            $s = json_decode($fila->contenido, true, 512, JSON_THROW_ON_ERROR);
            $toma = $s['tomaMuestra'] ?? null;

            return ['id' => 'clinico:'.$fila->id, 'solicitudId' => $fila->id, 'codigo' => 'LAB-'.strtoupper(substr($fila->id, 0, 8)),
                'paciente' => $s['paciente'], 'ci' => $s['ci'], 'especialidad' => $s['medico'] ?: 'No especificada',
                'pruebas' => array_column($s['estudios'], 'nombre'), 'estado' => 'INFORMADO',
                'solicitadoEn' => $s['fecha'], 'realizadoEn' => $toma['tomadaEn'] ?? null, 'publicadoEn' => $s['finalizadoEn'] ?? null,
                'fechaResultado' => $s['fechaResultado'] ?? null, 'informe' => null, 'observacion' => $s['observacion'] ?? '',
                'estudios' => array_map(fn (array $e): array => ['id' => $e['id'], 'nombre' => $e['nombre'],
                    'notas' => $e['notas'] ?? '', 'metodologia' => $e['metodologia'] ?? '',
                    'resultados' => array_map(fn (array $r): array => ['id' => $r['id'], 'parametro' => $r['parametro'], 'valor' => $r['valor'],
                        'unidad' => $r['unidad'], 'referencia' => $r['referencia'], 'rangoReferencia' => $r['rangoReferencia'] ?? null,
                        'notaReferencia' => $r['notaReferencia'] ?? ''], $e['resultados'])], $s['estudios'])];
        });

        return response()->json(['data' => $datos])->header('Cache-Control', 'private, no-store');
    }
}
