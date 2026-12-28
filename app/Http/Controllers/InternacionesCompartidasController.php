<?php

namespace App\Http\Controllers;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Flows\Emergencias\Http\EmergenciasController;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class InternacionesCompartidasController extends Controller
{
    private function puedeEditarAntecedentes(): bool
    {
        $id = request()->user()?->id;
        if (! $id) {
            return false;
        }
        $acceso = app(AccesoCompartido::class);

        return $acceso->esAdministrador($id) || in_array('CONSULTAS_ATENDER', $acceso->permisos($id), true);
    }

    public function index(): JsonResponse
    {
        $mostrar = $this->puedeEditarAntecedentes();

        return response()->json(['data' => DB::table('internaciones_compartidas')->orderByDesc('created_at')->get()->map(fn (object $registro): array => $this->presentar($registro, $mostrar))])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, string $emergencia): JsonResponse
    {
        $datos = $request->validate([
            'id' => ['required', 'uuid'], 'sala' => ['required', 'string', 'max:100'],
            'fechaIngreso' => ['required', 'date_format:Y-m-d'], 'horaIngreso' => ['required', 'date_format:H:i'],
            'servicio' => ['required', Rule::in(['Internación', 'UCI'])],
            'cama' => ['required_if:servicio,UCI', 'nullable', 'string', 'max:100', Rule::when($request->input('servicio') === 'UCI', Rule::in(['1', '2']))],
        ]);

        try {
            return DB::transaction(function () use ($request, $emergencia, $datos): JsonResponse {
                $origen = DB::table('emergencias')->where('id', $emergencia)->lockForUpdate()->first() ?? abort(404);
                $existente = DB::table('internaciones_compartidas')->where('emergencia_id', $emergencia)->first();
                if ($existente) {
                    abort_unless($existente->id === $datos['id'], 409, 'La atención ya tiene un traslado registrado.');
                    $guardado = json_decode($existente->datos, true);
                    foreach (['sala', 'horaIngreso', 'servicio'] as $campo) {
                        abort_unless($guardado[$campo] === $datos[$campo], 409, 'Este traslado ya se registró con otros datos.');
                    }
                    abort_unless(($guardado['cama'] ?? null) === ($datos['cama'] ?? null), 409, 'Este traslado ya se registró con otra cama.');

                    return response()->json(['data' => $this->presentar($existente), 'cuenta' => $this->cuenta($emergencia)]);
                }
                $atencion = DB::table('atenciones')->where('id', $origen->atencion_id)->first();
                abort_if($atencion->finalizada_en, 422, 'La atención ya fue finalizada.');
                $ingreso = json_decode($origen->datos_ingreso, true) ?: [];
                $identidad = $ingreso['identidad'] ?? json_decode($origen->identidad_provisional ?? '{}', true) ?: [];
                $ci = Str::upper(preg_replace('/[\s-]+/', '', $identidad['documento'] ?? '') ?? '');
                abort_if($ci === '', 422, 'Identifica al paciente antes del traslado.');
                $registro = [...$datos, 'pacienteId' => $atencion->paciente_id,
                    'paciente' => trim(($identidad['nombres'] ?? '').' '.($identidad['apellidos'] ?? '')) ?: 'PACIENTE SIN IDENTIFICAR',
                    'ci' => $ci, 'medico' => 'Pendiente de asignación', 'motivo' => 'Traslado desde Emergencias',
                    'fecha' => now()->format('d/m/Y'), 'fechaIngreso' => Carbon::parse($datos['fechaIngreso'])->format('d/m/Y'),
                    'estado' => 'preinternacion', 'origen' => 'Emergencias', 'tipoSala' => $datos['servicio'] === 'UCI' ? 'UCI' : 'Sala de internación',
                    'datosPaciente' => ['nacimiento' => $identidad['nacimiento'] ?? '', 'sexo' => $identidad['sexo'] ?? '', 'responsableNombre' => $identidad['familiar'] ?? '']];
                DB::table('internaciones_compartidas')->insert([
                    'id' => $datos['id'], 'emergencia_id' => $emergencia, 'ci_activo' => $ci,
                    'reserva_activa' => Str::upper(trim($datos['sala'])).'|'.$datos['fechaIngreso'].'|'.$datos['horaIngreso'].(! empty($datos['cama']) ? '|'.$datos['cama'] : ''),
                    'cama_activa' => ! empty($datos['cama']) ? Str::upper(trim($datos['sala']).'|'.trim($datos['cama'])) : null,
                    'datos' => json_encode($registro), 'creado_por' => $request->user()?->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $cierre = Request::create('/', 'POST', ['condicionEgreso' => 'vivo', 'causaEgreso' => 'internacion', 'observacionEgreso' => 'Traslado a '.$datos['servicio'].' · '.$datos['sala']]);
                $cierre->setUserResolver($request->getUserResolver());
                $cuenta = app(EmergenciasController::class)->cierre($cierre, $emergencia)->getData(true);

                return response()->json(['data' => $this->presentar(DB::table('internaciones_compartidas')->where('id', $datos['id'])->first()), 'cuenta' => $cuenta], 201);
            });
        } catch (QueryException $error) {
            if ($error->getCode() === '23505' || str_contains($error->getMessage(), 'UNIQUE constraint failed')) {
                abort(409, 'El paciente o la sala ya tienen una internación o reserva activa.');
            }
            throw $error;
        }
    }

    public function storeRecepcion(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'pacienteId' => ['required', 'uuid', 'exists:pacientes,id'],
            'profesionalId' => ['required', 'uuid', Rule::exists('usuarios.profesionales', 'id')->where('activo', true)],
            'motivo' => ['required', 'string', 'max:2000'],
            'fechaIngreso' => ['required', 'date_format:Y-m-d'],
            'horaIngreso' => ['required', 'date_format:H:i'],
            'origen' => ['required', Rule::in(['Emergencia', 'Consulta externa', 'Referencia'])],
            'servicio' => ['required', Rule::in(['Medicina interna', 'Terapia intensiva', 'Cirugía', 'Pediatría', 'Ginecología y obstetricia'])],
            'observaciones' => ['nullable', 'string', 'max:4000'],
            'datosPaciente' => ['required', 'array:nombre,ci,nacimiento,sexo,estadoCivil,ocupacion,direccion,telefono,responsableNombre,responsableCi,responsableNacimiento,responsableDireccion,responsableTelefono'],
            'datosPaciente.*' => ['nullable', 'string', 'max:500'],
            'datosPaciente.direccion' => ['required', 'string', 'max:500'],
            'datosPaciente.telefono' => ['required', 'string', 'max:500'],
        ]);

        $profesional = DB::connection('usuarios')->table('profesionales')
            ->where('id', $datos['profesionalId'])->where('activo', true)
            ->first(['nombres', 'apellidos']) ?? abort(422, 'Selecciona un médico activo.');

        try {
            return DB::transaction(function () use ($request, $datos, $profesional): JsonResponse {
                $paciente = DB::table('pacientes')->where('id', $datos['pacienteId'])->lockForUpdate()->first() ?? abort(404);
                $ci = Str::upper(preg_replace('/[\s-]+/', '', $paciente->ci ?? '') ?? '');
                abort_if($ci === '', 422, 'El paciente debe tener un documento registrado.');
                $nombre = trim(implode(' ', [$paciente->nombres, $paciente->apellido_paterno, $paciente->apellido_materno]));
                $id = (string) Str::uuid();
                $registro = [
                    ...$datos,
                    'paciente' => $nombre,
                    'ci' => $ci,
                    'medico' => trim($profesional->nombres.' '.$profesional->apellidos),
                    'fecha' => now()->format('d/m/Y'),
                    'estado' => 'preinternacion',
                    'datosPaciente' => [...$datos['datosPaciente'], 'nombre' => $nombre, 'ci' => $ci],
                ];
                DB::table('internaciones_compartidas')->insert([
                    'id' => $id,
                    'paciente_id' => $paciente->id,
                    'ci_activo' => $ci,
                    'datos' => json_encode($registro, JSON_THROW_ON_ERROR),
                    'creado_por' => $request->user()->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return response()->json(['data' => $this->presentar(DB::table('internaciones_compartidas')->where('id', $id)->first())], 201);
            });
        } catch (QueryException $error) {
            if ($error->getCode() === '23505' || str_contains($error->getMessage(), 'UNIQUE constraint failed')) {
                abort(409, 'El paciente ya tiene una internación activa o pendiente.');
            }
            throw $error;
        }
    }

    public function update(Request $request, string $internacion): JsonResponse
    {
        $datos = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'dietaRegistrada' => ['sometimes', 'required', 'array:nombre,tipo,consistencia,restricciones,entregada'],
            'dietaRegistrada.entregada' => ['sometimes', 'boolean'],
            'dietaRegistrada.nombre' => ['required_with:dietaRegistrada', 'string', 'max:250'],
            'dietaRegistrada.tipo' => ['required_with:dietaRegistrada', 'string', 'max:250'],
            'dietaRegistrada.consistencia' => ['required_with:dietaRegistrada', 'string', 'max:250'],
            'dietaRegistrada.restricciones' => ['nullable', 'string', 'max:3000'],
            'antecedentes' => ['sometimes', 'array:vivienda,serviciosBasicos,alimentacion,habitos,hipertension,diabetes,tuberculosis,chagas,cardiopatia,asma,epoc,enfermedadRenal,otroPatologico,quirurgicos,alergicos,familiares', 'size:16'],
            'antecedentes.*' => ['nullable', 'string', 'max:5000'],
            'alergias' => ['sometimes', 'required', 'array:estado,registros'],
            'alergias.estado' => ['required_with:alergias', Rule::in(['no_investigado', 'sin_alergias', 'con_alergias'])],
            'alergias.registros' => ['present_with:alergias', 'array', 'max:30', Rule::when($request->input('alergias.estado') === 'con_alergias', ['min:1'], ['size:0'])],
            'alergias.registros.*' => ['array:sustancia,reaccion,gravedad'],
            'alergias.registros.*.sustancia' => ['required', 'string', 'max:200'],
            'alergias.registros.*.reaccion' => ['required', 'string', 'max:500'],
            'alergias.registros.*.gravedad' => ['required', Rule::in(['desconocida', 'leve', 'moderada', 'grave'])],
            'estado' => ['sometimes', Rule::in(['confirmada', 'alta'])],
            'sala' => ['sometimes', 'required', 'string', 'max:100'], 'cama' => ['sometimes', 'required', 'string', 'max:100'],
            'tipoSala' => ['sometimes', 'string', 'max:100'], 'fechaIngreso' => ['sometimes', 'string', 'max:40'],
        ]);

        if (isset($datos['dietaRegistrada'])) {
            $acceso = app(AccesoCompartido::class);
            $id = $request->user()->id;
            abort_unless($acceso->esAdministrador($id) || in_array('COCINA_GESTIONAR', $acceso->permisos($id), true), 403, 'No tienes permiso para registrar dietas.');
            abort_if(count($datos) !== 2, 422, 'Registra la dieta por separado.');
        }
        if (isset($datos['antecedentes'])) {
            abort_unless($this->puedeEditarAntecedentes(), 403);
            $datos['antecedentes'] = array_map(fn ($valor) => $valor ?? '', $datos['antecedentes']);
        }
        if (isset($datos['alergias'])) {
            abort_unless($this->puedeEditarAntecedentes(), 403, 'Solo el personal médico autorizado puede registrar alergias.');
            abort_if(count($datos) !== 2, 422, 'Registra las alergias por separado.');
            $usuario = $request->user();
            $datos['alergias']['registradaEn'] = now()->toIso8601String();
            $datos['alergias']['registradaPor'] = trim(($usuario->nombres ?? $usuario->nombre ?? '').' '.($usuario->apellidos ?? '')) ?: 'Profesional';
            $datos['alergias']['usuarioId'] = $usuario->id;
        }
        try {
            return DB::transaction(function () use ($internacion, $datos): JsonResponse {
                $registro = DB::table('internaciones_compartidas')->where('id', $internacion)->lockForUpdate()->first() ?? abort(404);
                abort_if($registro->revision !== $datos['revision'], 409, 'La internación cambió en otra PC. Actualiza el listado.');
                $anterior = json_decode($registro->datos, true);
                abort_if($anterior['estado'] === 'alta', 422, 'La internación ya tiene el alta registrada.');
                if (isset($datos['alergias'])) {
                    $historial = $anterior['historialAlergias'] ?? [];
                    if (isset($anterior['alergias'])) {
                        $historial[] = $anterior['alergias'];
                    }
                    $datos['historialAlergias'] = $historial;
                }
                if (isset($datos['dietaRegistrada'])) {
                    abort_unless($anterior['estado'] === 'confirmada', 422, 'La internación debe estar confirmada.');
                    $entregada = (bool) ($datos['dietaRegistrada']['entregada'] ?? false);
                    unset($datos['dietaRegistrada']['entregada']);
                    $historial = $anterior['historialDietas'] ?? [];
                    if (! $historial && isset($anterior['dietaRegistrada'])) {
                        $historial[] = [...$anterior['dietaRegistrada'], 'fecha' => null, 'entregada' => false];
                    }
                    $historial[] = [
                        ...$datos['dietaRegistrada'],
                        'fecha' => now()->toIso8601String(),
                        'entregada' => $entregada,
                    ];
                    $datos['historialDietas'] = $historial;
                }
                $nuevo = [...$anterior, ...$datos];
                if ($nuevo['estado'] === 'confirmada') {
                    abort_if(empty($nuevo['sala']) || empty($nuevo['cama']), 422, 'Selecciona la sala y cama.');
                } elseif ($nuevo['estado'] === 'alta') {
                    abort_unless($anterior['estado'] === 'confirmada', 422, 'Confirma la internación antes del alta.');
                    $nuevo['fechaAlta'] = now()->format('d/m/Y');
                } else {
                    abort(422, 'Confirma la internación para modificarla.');
                }
                DB::table('internaciones_compartidas')->where('id', $internacion)->update([
                    'datos' => json_encode($nuevo), 'revision' => $registro->revision + 1, 'updated_at' => now(),
                    'reserva_activa' => null, 'ci_activo' => $nuevo['estado'] === 'alta' ? null : $registro->ci_activo,
                    'cama_activa' => $nuevo['estado'] === 'alta' ? null : Str::upper(trim($nuevo['sala']).'|'.trim($nuevo['cama'])),
                ]);

                return response()->json(['data' => $this->presentar(DB::table('internaciones_compartidas')->where('id', $internacion)->first())]);
            });
        } catch (QueryException $error) {
            if ($error->getCode() === '23505' || str_contains($error->getMessage(), 'UNIQUE constraint failed')) {
                abort(409, 'La cama seleccionada ya está ocupada.');
            }
            throw $error;
        }
    }

    public function registrarOrden(Request $request, string $internacion): JsonResponse
    {
        abort_unless($this->puedeEditarAntecedentes(), 403, 'Solo el personal médico autorizado puede registrar órdenes.');
        $datos = $request->validate([
            'revision' => ['required', 'integer', 'min:1'], 'id' => ['required', 'uuid'],
            'tipo' => ['required', Rule::in(['medicamentos', 'laboratorio', 'imagenologia', 'dieta'])],
            'detalle' => ['required', 'string', 'max:5000'],
            'solicitudLaboratorioId' => ['sometimes', 'uuid'],
        ]);

        return $this->modificarOrdenes($request, $internacion, function (array $ordenes) use ($datos, $request): array {
            foreach ($ordenes as $orden) {
                if ($orden['id'] === $datos['id']) {
                    abort_unless($orden['tipo'] === $datos['tipo'] && $orden['detalle'] === $datos['detalle'], 409, 'La orden ya existe con otros datos.');

                    return $ordenes;
                }
            }
            $cambio = $this->autorCambioOrden($request, true, 'Registro inicial de la orden.');
            array_unshift($ordenes, [
                'id' => $datos['id'], 'tipo' => $datos['tipo'], 'detalle' => $datos['detalle'],
                'fecha' => now()->format('d/m/Y'), 'creadaEn' => now()->toIso8601String(), 'activa' => true,
                'medico' => $cambio['medico'], 'historial' => [$cambio],
                'solicitudLaboratorioId' => $datos['solicitudLaboratorioId'] ?? null,
            ]);

            return $ordenes;
        });
    }

    public function estadoOrden(Request $request, string $internacion, string $orden): JsonResponse
    {
        abort_unless($this->puedeEditarAntecedentes(), 403, 'Solo el personal médico autorizado puede cambiar el estado de una orden.');
        $datos = $request->validate([
            'revision' => ['required', 'integer', 'min:1'], 'activa' => ['required', 'boolean'],
            'motivo' => ['required', 'string', 'max:1000'],
        ]);

        return $this->modificarOrdenes($request, $internacion, function (array $ordenes) use ($datos, $request, $orden): array {
            $indice = array_search($orden, array_column($ordenes, 'id'), true);
            abort_if($indice === false, 404, 'La orden no pertenece a esta internación.');
            $activa = (bool) $datos['activa'];
            if ($ordenes[$indice]['activa'] !== $activa) {
                $ordenes[$indice]['activa'] = $activa;
                $ordenes[$indice]['historial'][] = $this->autorCambioOrden($request, $activa, $datos['motivo']);
            }

            return $ordenes;
        });
    }

    private function autorCambioOrden(Request $request, bool $activa, string $motivo): array
    {
        $usuario = $request->user();

        return [
            'activa' => $activa, 'motivo' => $motivo, 'fecha' => now()->toIso8601String(),
            'usuarioId' => $usuario->id,
            'medico' => trim(($usuario->nombres ?? $usuario->nombre ?? '').' '.($usuario->apellidos ?? '')) ?: 'Profesional',
        ];
    }

    private function modificarOrdenes(Request $request, string $internacion, \Closure $modificar): JsonResponse
    {
        return DB::transaction(function () use ($request, $internacion, $modificar): JsonResponse {
            $registro = DB::table('internaciones_compartidas')->where('id', $internacion)->lockForUpdate()->first() ?? abort(404);
            abort_if($registro->revision !== $request->integer('revision'), 409, 'La internación cambió en otra PC. Actualiza las órdenes antes de continuar.');
            $datos = json_decode($registro->datos, true);
            abort_unless($datos['estado'] === 'confirmada', 422, 'Solo se pueden modificar órdenes de una internación activa.');
            $anteriores = $datos['ordenesMedicas'] ?? [];
            $datos['ordenesMedicas'] = $modificar($anteriores);
            if ($datos['ordenesMedicas'] !== $anteriores) {
                DB::table('internaciones_compartidas')->where('id', $internacion)->update([
                    'datos' => json_encode($datos), 'revision' => $registro->revision + 1, 'updated_at' => now(),
                ]);
            }

            return response()->json(['data' => $this->presentar(DB::table('internaciones_compartidas')->where('id', $internacion)->first())]);
        });
    }

    private function presentar(object $registro, ?bool $mostrar = null): array
    {
        $datos = json_decode($registro->datos, true);
        if (isset($datos['antecedentes']) && ! ($mostrar ?? $this->puedeEditarAntecedentes())) {
            unset($datos['antecedentes']);
        }
        if (! ($mostrar ?? $this->puedeEditarAntecedentes())) {
            $id = request()->user()?->id;
            $enfermeria = $id && in_array('SIGNOS_VITALES_REGISTRAR', app(AccesoCompartido::class)->permisos($id), true);
            if (! $enfermeria) {
                unset($datos['alergias']);
            } elseif (isset($datos['alergias'])) {
                unset($datos['alergias']['usuarioId']);
            }
            unset($datos['historialAlergias']);
        }

        return [...$datos, 'id' => $registro->id, 'revision' => $registro->revision, 'compartida' => true];
    }

    private function cuenta(string $emergencia): array
    {
        $cuentas = app(EmergenciasController::class)->index()->getData(true)['cuentas'];

        return collect($cuentas)->firstWhere('id', $emergencia);
    }
}
