<?php

namespace App\Http\Controllers;

use App\Flows\Atenciones\AgendaMedica;
use App\Flows\Atenciones\ProfesionalesCompartidos;
use App\Flows\Autenticacion\AccesoCompartido;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CitasController extends Controller
{
    public function registroAtencion(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        $usuarioId = $request->user()->id;
        $administrador = $acceso->esAdministrador($usuarioId);
        $profesionalId = null;
        $puedeVerDetalle = $administrador;
        if (! $administrador) {
            $permisos = $acceso->permisos($usuarioId);
            $profesionalId = DB::connection('usuarios')->table('profesionales')
                ->where('usuario_id', $usuarioId)->where('activo', true)->where('tipo', 'Médico/a')->value('id');
            $consultaClinica = in_array('CONSULTAS_ATENDER', $permisos, true) || in_array('CONSULTORIO_VER', $permisos, true);
            abort_unless(in_array('SIGNOS_VITALES_REGISTRAR', $permisos, true) || ($profesionalId && $consultaClinica), 403);
            $puedeVerDetalle = (bool) $profesionalId && $consultaClinica;
        }

        $registros = DB::table('atenciones_consulta as a')
            ->join('citas as c', 'c.id', '=', 'a.cita_id')
            ->join('pacientes as p', 'p.id', '=', 'c.paciente_id')
            ->whereNotNull('a.finalizada_en')
            ->when(! $administrador && $profesionalId, fn (Builder $consulta) => $consulta->where('c.profesional_id', $profesionalId))
            ->select(['c.id', 'c.paciente_id', 'c.doctor', 'c.especialidad', 'c.consultorio', 'c.fecha', 'c.hora', 'c.tipo', 'p.nombres', 'p.apellido_paterno', 'p.apellido_materno', 'p.ci', 'a.created_at as iniciada_en', 'a.finalizada_en', 'a.contenido->motivo as motivo_consulta'])
            ->orderByDesc('c.fecha')->orderByDesc('c.hora')->orderByDesc('c.id')->paginate(100);
        $registros->through(fn (object $registro): array => [
            'id' => (string) $registro->id, 'pacienteId' => $registro->paciente_id,
            'paciente' => trim($registro->nombres.' '.$registro->apellido_paterno.' '.$registro->apellido_materno), 'ci' => $registro->ci,
            'doctor' => $registro->doctor, 'especialidad' => $registro->especialidad, 'consultorio' => $registro->consultorio,
            'fecha' => $registro->fecha, 'hora' => $registro->hora, 'tipo' => $registro->tipo,
            'motivoConsulta' => $registro->motivo_consulta ?? '', 'atencionIniciadaEn' => $registro->iniciada_en,
            'atencionFinalizadaEn' => $registro->finalizada_en, 'puedeVerDetalle' => $puedeVerDetalle,
        ]);

        return response()->json($registros)->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        $consulta = $this->consulta();
        $usuario = $request->user();

        // Un médico solo puede conocer la agenda vinculada a su propio perfil.
        // Recepción y triaje no tienen perfil médico y conservan la agenda operativa.
        if ($usuario && ! $acceso->esAdministrador($usuario->id)) {
            $profesionalId = DB::connection('usuarios')->table('profesionales')
                ->where('usuario_id', $usuario->id)->where('activo', true)->where('tipo', 'Médico/a')->value('id');

            if ($profesionalId) {
                $consulta->where('citas.profesional_id', $profesionalId);
            }
        }

        return response()->json($consulta->orderBy('citas.fecha')->orderBy('citas.hora')->get()->map(fn ($cita) => $this->presentar($cita)));
    }

    public function store(Request $request, AgendaMedica $agenda): JsonResponse
    {
        $datos = $request->validate([
            'paciente_id' => ['required', 'uuid', 'exists:pacientes,id'],
            'profesional_id' => ['sometimes', 'nullable', 'uuid'],
            'servicio_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'doctor' => ['required', 'string', 'max:180'], 'especialidad' => ['required', 'string', 'max:120'],
            'consultorio' => ['sometimes', 'string', 'max:150'], 'fecha' => ['required', 'date_format:Y-m-d'],
            'sucursal_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'consultorio_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'hora' => ['required', 'date_format:H:i'], 'estado' => ['required', Rule::in(['por_confirmar', 'confirmada'])],
            'tipo' => ['sometimes', Rule::in(['consulta', 'reconsulta'])],
            'cita_origen_id' => ['required_if:tipo,reconsulta', 'nullable', 'integer', 'exists:citas,id'],
        ]);
        if (Carbon::parse($datos['fecha'].' '.$datos['hora'], 'America/La_Paz')->lessThanOrEqualTo(now('America/La_Paz'))) {
            throw ValidationException::withMessages(['hora' => 'Selecciona una fecha y hora futura.']);
        }
        $profesional = $agenda->resolver($datos['profesional_id'] ?? null, $datos['doctor']);
        $datos['profesional_id'] = $profesional->id;
        $datos['doctor'] = trim($profesional->nombres.' '.$profesional->apellidos);
        if (($datos['tipo'] ?? 'consulta') === 'reconsulta') {
            $origen = DB::table('citas')->where('id', $datos['cita_origen_id'])->first();
            if (! $origen || $origen->paciente_id !== $datos['paciente_id'] || $origen->estado === 'cancelada'
                || $origen->profesional_id !== ($datos['profesional_id'] ?? null) || $datos['fecha'] < $origen->fecha) {
                throw ValidationException::withMessages(['cita_origen_id' => 'La reconsulta debe corresponder al paciente y médico de la consulta original, en una fecha igual o posterior.']);
            }
        } elseif (! empty($datos['cita_origen_id'])) {
            throw ValidationException::withMessages(['cita_origen_id' => 'Solo una reconsulta puede tener una cita de origen.']);
        }
        if (! empty($datos['servicio_id'])) {
            $existe = DB::connection('usuarios')->table('servicios as s')
                ->join('tipos_inventario as t', 't.id', '=', 's.tipo_id')
                ->leftJoin('unidades_inventario as u', 'u.id', '=', 's.unidad_id')
                ->where('s.id', $datos['servicio_id'])->where('s.estado', 'ACTIVO')
                ->where('t.activo', true)->where(fn ($q) => $q->whereNull('s.unidad_id')->orWhere('u.activo', true))->exists();
            if (! $existe) {
                throw ValidationException::withMessages(['servicio_id' => 'Selecciona un servicio activo del catálogo contable.']);
            }
        }
        try {
            $id = DB::transaction(function () use ($datos, $agenda): int {
                $nombre = mb_strtolower(trim($datos['doctor']));
                $horario = $agenda->validar($datos);
                $datos['sucursal_id'] = $horario['sucursal_id'];
                $datos['consultorio_id'] = $horario['consultorio_id'];
                $datos['consultorio'] = $horario['consultorio'];
                if (DB::connection()->getDriverName() === 'pgsql') {
                    DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['cita:'.$nombre.'|'.$datos['fecha'].'|'.$datos['hora']]);
                    DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['sala:'.$datos['consultorio_id'].'|'.$datos['fecha'].'|'.$datos['hora']]);
                }
                if (Carbon::parse($datos['fecha'].' '.$datos['hora'], 'America/La_Paz')->lessThanOrEqualTo(now('America/La_Paz'))) {
                    throw ValidationException::withMessages(['hora' => 'Selecciona una fecha y hora futura.']);
                }
                $ocupada = DB::table('citas')->whereDate('fecha', $datos['fecha'])->whereTime('hora', $datos['hora'].':00')
                    ->where('estado', '!=', 'cancelada')->where(function (Builder $consulta) use ($datos, $nombre): void {
                        if (! empty($datos['profesional_id'])) {
                            $consulta->where('profesional_id', $datos['profesional_id'])
                                ->orWhere(fn (Builder $anterior) => $anterior->whereNull('profesional_id')->whereRaw('LOWER(TRIM(doctor)) = ?', [$nombre]));
                        } else {
                            $consulta->whereRaw('LOWER(TRIM(doctor)) = ?', [$nombre]);
                        }
                    })->exists();
                if ($ocupada) {
                    throw ValidationException::withMessages(['hora' => 'El médico ya tiene una cita en ese horario. Selecciona otra hora.']);
                }
                $salaOcupada = DB::table('citas')->whereDate('fecha', $datos['fecha'])->whereTime('hora', $datos['hora'].':00')->where('estado', '!=', 'cancelada')
                    ->where(fn (Builder $q) => $q->where('consultorio_id', $datos['consultorio_id'])->orWhere(fn (Builder $anterior) => $anterior->whereNull('consultorio_id')->whereRaw('LOWER(TRIM(consultorio)) = ?', [mb_strtolower($datos['consultorio'])])))->exists();
                if ($salaOcupada) {
                    throw ValidationException::withMessages(['hora' => 'El consultorio ya tiene una cita en ese horario.']);
                }

                return DB::table('citas')->insertGetId([...$datos,
                    'reserva_horario' => 'sala:'.$datos['consultorio_id'].'|'.$datos['fecha'].'|'.$datos['hora'],
                    'created_at' => now(), 'updated_at' => now()]);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['hora' => 'El consultorio ya tiene una cita en ese horario.']);
        }

        return response()->json($this->presentar($this->consulta()->where('citas.id', $id)->first()), 201);
    }

    public function estado(Request $request, string $cita): JsonResponse
    {
        $datos = $request->validate(['estado' => ['required', Rule::in(['confirmada', 'cancelada'])]]);
        $actual = $this->consulta()->where('citas.id', $cita)->first();
        abort_unless($actual, 404);
        if ($datos['estado'] === 'confirmada' && $actual->profesional_id) {
            app(ProfesionalesCompartidos::class)->buscar($actual->profesional_id, 'Médico/a');
        }
        abort_if($actual->estado === 'cancelada' && $datos['estado'] !== 'cancelada', 422, 'La cita fue cancelada. Registra una nueva cita.');
        DB::table('citas')->where('id', $cita)->update([...$datos, ...($datos['estado'] === 'cancelada' ? ['reserva_horario' => null] : []), 'updated_at' => now()]);

        return response()->json($this->presentar($this->consulta()->where('citas.id', $cita)->first()));
    }

    private function consulta(): Builder
    {
        return DB::table('citas')->join('pacientes', 'pacientes.id', '=', 'citas.paciente_id')
            ->select(['citas.*', 'pacientes.nombres', 'pacientes.apellido_paterno', 'pacientes.apellido_materno', 'pacientes.ci', 'pacientes.fecha_nacimiento', 'pacientes.direccion_domicilio'])
            ->selectSub(DB::table('valoraciones_signos_vitales')->selectRaw('count(*)')->whereColumn('cita_id', 'citas.id'), 'cantidad_valoraciones')
            ->selectSub(DB::table('atenciones_consulta')->select('created_at')->whereColumn('cita_id', 'citas.id'), 'atencion_iniciada_en')
            ->selectSub(DB::table('atenciones_consulta')->select('finalizada_en')->whereColumn('cita_id', 'citas.id'), 'atencion_finalizada_en');
    }

    private function presentar(object $cita): array
    {
        return ['id' => (string) $cita->id, 'pacienteId' => $cita->paciente_id,
            'profesionalId' => $cita->profesional_id,
            'servicioId' => $cita->servicio_id,
            'sucursalId' => $cita->sucursal_id, 'consultorioId' => $cita->consultorio_id,
            'tipo' => $cita->tipo, 'citaOrigenId' => $cita->cita_origen_id, 'atencionFinalizadaEn' => $cita->atencion_finalizada_en,
            'atencionIniciadaEn' => $cita->atencion_iniciada_en,
            'paciente' => trim($cita->nombres.' '.$cita->apellido_paterno.' '.$cita->apellido_materno),
            'nombre' => $cita->nombres, 'apellidos' => trim($cita->apellido_paterno.' '.$cita->apellido_materno),
            'ci' => $cita->ci, 'fechaNacimiento' => $cita->fecha_nacimiento,
            'edad' => (int) Carbon::parse($cita->fecha_nacimiento)->age,
            'domicilio' => $cita->direccion_domicilio, 'doctor' => $cita->doctor,
            'especialidad' => $cita->especialidad, 'consultorio' => $cita->consultorio,
            'fecha' => $cita->fecha, 'hora' => $cita->hora, 'estado' => $cita->estado, 'signosRegistrados' => (int) $cita->cantidad_valoraciones > 0];
    }
}
