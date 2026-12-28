<?php

namespace App\Http\Controllers;

use App\Flows\Autenticacion\AccesoCompartido;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ValoracionesSignosVitalesController extends Controller
{
    public function show(Request $request, int $cita, AccesoCompartido $acceso): JsonResponse
    {
        $this->autorizar($request, $cita, $acceso);
        $valoracion = DB::table('valoraciones_signos_vitales')->where('cita_id', $cita)->orderByDesc('id')->first();

        return response()->json(['data' => $valoracion ? $this->presentar($valoracion) : null,
            'bloqueadaEnfermeria' => DB::table('atenciones_consulta')->where('cita_id', $cita)->exists()]);
    }

    public function store(Request $request, int $cita, AccesoCompartido $acceso): JsonResponse
    {
        $this->autorizar($request, $cita, $acceso, true);
        $datos = $request->validate(['version' => ['present', 'nullable', 'integer', 'min:1'], 'valores' => ['required', 'array', 'min:1', 'max:500'], 'valores.*' => ['required', 'string', 'max:200']]);
        $definiciones = DB::table('configuracion_signos_vitales as s')->join('servicio_signo_vital as ss', 'ss.signo_id', '=', 's.id')
            ->where('ss.servicio_id', 'consulta-ambulatoria')->where('s.activo', true)->select('s.*')->get();
        $permitidos = [];
        foreach ($definiciones as $signo) {
            $componentes = $signo->componentes ? json_decode($signo->componentes, true, 512, JSON_THROW_ON_ERROR) : [];
            if ($componentes) {
                foreach ($componentes as $componente) {
                    $permitidos[$signo->id.'::'.$componente['id']] = ['nombre' => $signo->nombre.' · '.$componente['nombre'], 'unidad' => $signo->abreviatura, 'tipo' => 'Número decimal'];
                }
            } else {
                $permitidos[$signo->id] = ['nombre' => $signo->nombre, 'unidad' => $signo->abreviatura, 'tipo' => $signo->tipo];
            }
        }
        $mediciones = [];
        foreach ($datos['valores'] as $id => $valor) {
            $definicion = $permitidos[$id] ?? null;
            if (! $definicion || ! trim($valor)) {
                throw ValidationException::withMessages(['valores' => 'Solo se permiten mediciones activas y asignadas al servicio.']);
            }
            if ($definicion['tipo'] !== 'Texto' && (! is_numeric($valor) || ! is_finite((float) $valor) || ($definicion['tipo'] === 'Número entero' && floor((float) $valor) !== (float) $valor))) {
                throw ValidationException::withMessages(['valores' => 'Una medición no corresponde al tipo de dato configurado.']);
            }
            $mediciones[] = ['id' => $id, ...$definicion, 'valor' => trim($valor)];
        }
        $id = DB::transaction(function () use ($cita, $request, $mediciones, $datos, $acceso): int {
            $citaActual = DB::table('citas')->where('id', $cita)->lockForUpdate()->first();
            abort_unless($citaActual, 404);
            abort_if($citaActual->estado === 'cancelada', 422, 'La cita está cancelada.');
            if (DB::table('atenciones_consulta')->where('cita_id', $cita)->exists()) {
                $usuario = $request->user()->id;
                $puedeEditar = $acceso->esAdministrador($usuario);
                if (! $puedeEditar && in_array('CONSULTAS_ATENDER', $acceso->permisos($usuario), true)) {
                    $puedeEditar = $citaActual->profesional_id && DB::connection('usuarios')->table('profesionales')
                        ->where('id', $citaActual->profesional_id)->where('usuario_id', $usuario)->where('activo', true)->exists();
                }
                abort_unless($puedeEditar, 409, 'El médico ya inició la consulta. Enfermería solo puede consultar los signos vitales.');
            }
            $ultimaVersion = DB::table('valoraciones_signos_vitales')->where('cita_id', $cita)->max('id');
            abort_if(($ultimaVersion === null ? null : (int) $ultimaVersion) !== ($datos['version'] === null ? null : (int) $datos['version']), 409, 'La valoración cambió. Vuelve a cargarla antes de guardar.');

            return DB::table('valoraciones_signos_vitales')->insertGetId(['cita_id' => $cita, 'registrado_por' => $request->user()->id, 'mediciones' => json_encode($mediciones, JSON_THROW_ON_ERROR), 'created_at' => now()]);
        });

        return response()->json(['data' => $this->presentar(DB::table('valoraciones_signos_vitales')->where('id', $id)->first())], 201);
    }

    public function historialPaciente(Request $request, string $paciente, AccesoCompartido $acceso): JsonResponse
    {
        $acceso->exigir($request->user()->id, 'SIGNOS_VITALES_REGISTRAR');

        return response()->json(['data' => $this->historial($paciente)]);
    }

    public function perfilPaciente(Request $request, string $paciente): JsonResponse
    {
        $token = (string) config('services.perfil_signos_token');
        abort_unless($token !== '' && hash_equals($token, (string) $request->bearerToken()), 401);

        $historial = $this->historial($paciente);
        $instante = fn (array $toma) => Carbon::parse($toma['fecha'], config('app.timezone'));
        usort($historial, fn (array $a, array $b): int => $instante($b) <=> $instante($a));
        $resumen = ['altura' => null, 'peso' => null, 'ultimaMedicion' => null, 'alergias' => $this->alergiasPerfil($paciente)];
        foreach ($historial as $toma) {
            $fecha = $instante($toma)->toIso8601String();
            $mediciones = array_values(array_filter($toma['mediciones'], fn (array $medicion): bool => isset($medicion['valor']) && is_numeric($medicion['valor'])));
            if ($mediciones === []) {
                continue;
            }
            $resumen['ultimaMedicion'] ??= ['fecha' => $fecha, 'valores' => $mediciones];
            foreach ($mediciones as $medicion) {
                $campo = match ($medicion['id'] ?? '') {
                    'estatura', 'altura' => 'altura',
                    'peso' => 'peso',
                    default => null,
                };
                if ($campo !== null) {
                    $resumen[$campo] ??= [...$medicion, 'fecha' => $fecha];
                }
            }
            if ($resumen['altura'] && $resumen['peso']) {
                break;
            }
        }

        return response()->json($resumen)->header('Cache-Control', 'private, no-store');
    }

    private function alergiasPerfil(string $paciente): array
    {
        $registros = DB::table('internaciones_compartidas')->where('datos->pacienteId', $paciente)
            ->get(['datos', 'updated_at'])->map(function (object $registro): ?array {
                $datos = json_decode($registro->datos, true, 512, JSON_THROW_ON_ERROR);
                $alergias = $datos['alergias'] ?? null;
                if (! is_array($alergias)) {
                    return null;
                }

                return ['estado' => $alergias['estado'], 'registros' => $alergias['registros'],
                    'registradaEn' => $alergias['registradaEn'] ?? $registro->updated_at];
            })->filter()->sortByDesc(fn (array $alergias): int => Carbon::parse($alergias['registradaEn'])->getTimestamp())->first();

        return $registros ?? ['estado' => 'no_investigado', 'registros' => []];
    }

    public function historialPerfilPaciente(Request $request, string $paciente): JsonResponse
    {
        $token = (string) config('services.perfil_signos_token');
        abort_unless($token !== '' && hash_equals($token, (string) $request->bearerToken()), 401);

        $mediciones = array_map(function (array $toma): array {
            return [
                'id' => $toma['id'],
                'fecha' => Carbon::parse($toma['fecha'], config('app.timezone'))->toIso8601String(),
                'servicio' => $toma['servicio'],
                'valores' => array_values(array_map(fn (array $valor): array => [
                    'id' => (string) ($valor['id'] ?? ''), 'nombre' => (string) ($valor['nombre'] ?? ''),
                    'valor' => $valor['valor'], 'unidad' => (string) ($valor['unidad'] ?? ''),
                ], array_filter($toma['mediciones'], fn (array $valor): bool => isset($valor['valor']) && (is_string($valor['valor']) || is_numeric($valor['valor']))))),
            ];
        }, $this->historial($paciente));

        return response()->json(['data' => $mediciones])->header('Cache-Control', 'private, no-store');
    }

    private function historial(string $paciente): array
    {
        $historial = [];

        $valoraciones = DB::table('valoraciones_signos_vitales as v')
            ->join('citas as c', 'c.id', '=', 'v.cita_id')
            ->where('c.paciente_id', $paciente)
            ->orderBy('v.created_at')
            ->orderBy('v.id')
            ->get(['v.id', 'v.cita_id', 'v.mediciones', 'v.created_at']);

        foreach ($valoraciones as $valoracion) {
            $historial[] = [
                'id' => 'cita-'.$valoracion->cita_id.'-'.$valoracion->id,
                'fecha' => $valoracion->created_at,
                'servicioId' => 'consulta-ambulatoria',
                'servicio' => 'Consulta ambulatoria',
                'contexto' => 'Cita '.$valoracion->cita_id,
                'observacion' => '',
                'mediciones' => json_decode($valoracion->mediciones, true, 512, JSON_THROW_ON_ERROR),
            ];
        }

        $catalogo = DB::table('configuracion_signos_vitales')->get()->keyBy('id');
        $emergencias = DB::table('emergencias as e')
            ->join('atenciones as a', 'a.id', '=', 'e.atencion_id')
            ->where('a.paciente_id', $paciente)
            ->where('a.tipo', 'emergencia')
            ->orderBy('a.iniciada_en')
            ->get(['e.id', 'e.codigo_emergencia', 'e.datos_ingreso', 'a.iniciada_en']);

        foreach ($emergencias as $emergencia) {
            $ingreso = json_decode($emergencia->datos_ingreso ?? '[]', true, 512, JSON_THROW_ON_ERROR);
            foreach ($ingreso['signos'] ?? [] as $signo) {
                $mediciones = $signo['mediciones'] ?? [];
                if (! $mediciones) {
                    foreach ($signo['valores'] ?? [] as $id => $valor) {
                        $id = $id === 'saturacion' ? 'saturacionAmbiente' : (string) $id;
                        $definicion = $catalogo->get($id);
                        $mediciones[] = [
                            'id' => $id,
                            'nombre' => $definicion->nombre ?? $id,
                            'unidad' => $definicion->abreviatura ?? '',
                            'valor' => (string) $valor,
                        ];
                    }
                }
                $historial[] = [
                    'id' => 'emergencia-'.$emergencia->id.'-'.$signo['id'],
                    'fecha' => $signo['fecha'] ?? $emergencia->iniciada_en,
                    'servicioId' => 'emergencias',
                    'servicio' => 'Emergencias',
                    'contexto' => 'Atención '.$emergencia->codigo_emergencia,
                    'observacion' => $signo['observacion'] ?? '',
                    'mediciones' => $mediciones,
                ];
            }
        }

        usort($historial, fn (array $a, array $b): int => strcmp($a['fecha'], $b['fecha']));

        return $historial;
    }

    private function autorizar(Request $request, int $cita, AccesoCompartido $acceso, bool $escritura = false): void
    {
        $usuarioId = $request->user()->id;
        $registro = DB::table('citas')->where('id', $cita)->first();
        abort_unless($registro, 404);
        if ($acceso->esAdministrador($usuarioId)) {
            return;
        }
        $permisos = $acceso->permisos($usuarioId);
        if (in_array('SIGNOS_VITALES_REGISTRAR', $permisos, true)) {
            return;
        }
        abort_unless(in_array('CONSULTAS_ATENDER', $permisos, true) || (! $escritura && in_array('CONSULTORIO_VER', $permisos, true)), 403);
        $esProfesional = $registro->profesional_id && DB::connection('usuarios')->table('profesionales')->where('id', $registro->profesional_id)->where('usuario_id', $usuarioId)->where('activo', true)->exists();
        abort_unless($esProfesional, 403);
    }

    private function presentar(object $valoracion): array
    {
        $mediciones = json_decode($valoracion->mediciones, true, 512, JSON_THROW_ON_ERROR);

        return ['id' => $valoracion->id, 'citaId' => (string) $valoracion->cita_id, 'registradoPor' => $valoracion->registrado_por, 'registradoEn' => $valoracion->created_at, 'mediciones' => $mediciones, 'valores' => collect($mediciones)->pluck('valor', 'id')];
    }
}
