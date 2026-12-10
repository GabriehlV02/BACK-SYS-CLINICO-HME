<?php

namespace App\Flows\Pacientes\Http\Controllers;

use App\Flows\Atenciones\ProfesionalesCompartidos;
use App\Flows\Autenticacion\AccesoCompartido;
use App\Flows\Imagenologia\BuscadorEstudiosOrthanc;
use App\Flows\Imagenologia\Http\Controllers\OrthancController;
use App\Services\SincronizarPortalEstudios;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class EstudiosController
{
    public function biblioteca(): JsonResponse
    {
        return response()->json(['data' => DB::table('estudios')->join('pacientes', 'pacientes.id', '=', 'estudios.paciente_id')
            ->whereIn('estudios.tipo', ['TOMOGRAFIA', 'ECOGRAFIA', 'ECOCARDIOGRAMA', 'RADIOGRAFIA'])
            ->orderByDesc('estudios.solicitado_en')->get(['estudios.id', 'estudios.paciente_id', 'estudios.tipo', 'estudios.nombre', 'estudios.estado', 'estudios.indicaciones', 'estudios.solicitado_en', 'pacientes.nombres', 'pacientes.apellido_paterno', 'pacientes.apellido_materno', 'pacientes.ci'])]);
    }

    public function agenda(): JsonResponse
    {
        return response()->json(['data' => DB::table('estudios')->join('pacientes', 'pacientes.id', '=', 'estudios.paciente_id')
            ->whereIn('estudios.estado', ['SOLICITADO', 'EN_PROCESO'])->whereIn('estudios.tipo', ['TOMOGRAFIA', 'ECOGRAFIA', 'ECOCARDIOGRAMA', 'RADIOGRAFIA'])
            ->orderBy('estudios.solicitado_en')->get(['estudios.*', 'pacientes.nombres', 'pacientes.apellido_paterno', 'pacientes.apellido_materno', 'pacientes.ci'])]);
    }

    public function interpretaciones(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->asignados($request)->join('pacientes', 'pacientes.id', '=', 'estudios.paciente_id')
            ->where('estudios.estado', 'REALIZADO')->whereNull('estudios.informe')->whereIn('estudios.tipo', ['TOMOGRAFIA', 'ECOGRAFIA', 'ECOCARDIOGRAMA', 'RADIOGRAFIA'])
            ->orderBy('estudios.realizado_en')->get(['estudios.*', 'pacientes.nombres', 'pacientes.apellido_paterno', 'pacientes.apellido_materno', 'pacientes.ci'])]);
    }

    public function interpretacionesRealizadas(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->asignados($request)->join('pacientes', 'pacientes.id', '=', 'estudios.paciente_id')
            ->whereIn('estudios.estado', ['INFORMADO', 'ENTREGADO'])->whereNotNull('estudios.informe')
            ->whereIn('estudios.tipo', ['TOMOGRAFIA', 'ECOGRAFIA', 'ECOCARDIOGRAMA', 'RADIOGRAFIA'])
            ->orderByDesc('estudios.informado_en')->get(['estudios.*', 'pacientes.nombres', 'pacientes.apellido_paterno', 'pacientes.apellido_materno', 'pacientes.ci'])]);
    }

    public function subirArchivo(Request $request, string $estudio): JsonResponse
    {
        $usuario = $request->user();
        abort_unless($usuario, 401);
        $acceso = app(AccesoCompartido::class);
        if (! $acceso->esAdministrador($usuario->id)) {
            $acceso->exigir($usuario->id, 'ESTUDIOS_PUBLICAR');
        }
        $actual = DB::table('estudios')->where('id', $estudio)->first();
        abort_unless($actual, 404);
        abort_unless(in_array($actual->tipo, ['TOMOGRAFIA', 'ECOGRAFIA', 'ECOCARDIOGRAMA', 'RADIOGRAFIA'], true), 422);
        $data = $request->validate([
            'archivo' => ['required_without:orthanc_id', 'prohibits:orthanc_id', 'file', 'max:65536', 'mimes:pdf,jpg,jpeg,png,webp,dcm,dicom,zip,rar'],
            'orthanc_id' => ['required_without:archivo', 'prohibits:archivo', 'string', 'regex:/^[a-f0-9]{8}(?:-[a-f0-9]{8}){4}$/'],
            'medico_informante_id' => ['required', 'uuid'],
        ]);
        $medico = app(ProfesionalesCompartidos::class)->buscar($data['medico_informante_id'], 'Médico/a');
        if (! $medico->usuario_id || ! DB::connection('usuarios')->table('usuarios_sistema')->where('id', $medico->usuario_id)->where('estado', 'ACTIVO')->where('tipo_usuario', 'EMPRESA')->exists()) {
            throw ValidationException::withMessages(['medico_informante_id' => 'El médico debe tener una cuenta de usuario activa vinculada para recibir y elaborar sus informes.']);
        }
        $ruta = null;
        if (isset($data['orthanc_id'])) {
            $dicom = app(BuscadorEstudiosOrthanc::class)->obtener($data['orthanc_id']);
            $adjunto = ['tipo' => 'orthanc', 'orthanc_id' => $dicom['id'], 'nombre' => $dicom['descripcion'], 'study_instance_uid' => $dicom['studyInstanceUid'],
                'patient_id_dicom' => $dicom['patientIdDicom'], 'patient_name' => $dicom['patientName']];
        } else {
            $ruta = $data['archivo']->store("estudios/{$estudio}/toma", 'local');
            abort_unless($ruta, 500, 'No se pudo guardar el archivo del estudio.');
            $adjunto = ['tipo' => 'imagen', 'nombre' => $data['archivo']->getClientOriginalName(), 'mime' => $data['archivo']->getMimeType(), 'ruta' => $ruta];
        }
        $tabla = $this->tabla($actual->tipo);
        try {
            DB::transaction(function () use ($estudio, $tabla, $adjunto, $medico, $usuario): void {
                $actual = DB::table('estudios')->where('id', $estudio)->lockForUpdate()->first();
                abort_unless($actual && in_array($actual->estado, ['SOLICITADO', 'EN_PROCESO', 'REALIZADO'], true) && ! $actual->informe, 422, 'El estudio ya fue informado o cancelado y no admite nuevas cargas.');
                $detalle = DB::table($tabla)->where('estudio_id', $estudio)->first();
                abort_unless($detalle, 422, 'No se encontró el detalle del estudio.');
                $archivos = json_decode($detalle->archivos ?? '[]', true) ?: [];
                $archivos[] = $adjunto;
                $ahora = now();
                DB::table($tabla)->where('estudio_id', $estudio)->update(['archivos' => json_encode($archivos), 'updated_at' => $ahora]);
                DB::table('estudios')->where('id', $estudio)->update(['estado' => 'REALIZADO', 'realizado_en' => $ahora, 'updated_at' => $ahora,
                    'medico_informante_id' => $medico->id, 'medico_informante_nombre' => trim($medico->nombres.' '.$medico->apellidos), 'asignado_por' => $usuario->id, 'asignado_en' => $ahora]);
            });
        } catch (Throwable $error) {
            if ($ruta) {
                Storage::disk('local')->delete($ruta);
            }
            throw $error;
        }
        app(SincronizarPortalEstudios::class)->estudio($estudio);

        return response()->json(['data' => $this->adjuntarContenido(DB::table('estudios')->find($estudio))]);
    }

    public function verArchivo(Request $request, string $estudio): Response
    {
        $actual = DB::table('estudios')->where('id', $estudio)->first();
        abort_unless($actual, 404);
        $this->autorizarLectura($request, $actual);
        $detalle = DB::table($this->tabla($actual->tipo))->where('estudio_id', $estudio)->first();
        $archivos = json_decode($detalle->archivos ?? '[]', true) ?: [];
        $archivo = collect($archivos)->last(fn (array $item) => in_array($item['tipo'] ?? null, ['imagen', 'orthanc'], true));
        if (($archivo['tipo'] ?? null) === 'orthanc') {
            return app(OrthancController::class)->archivo($archivo['orthanc_id']);
        }
        abort_unless($archivo && Storage::disk('local')->exists($archivo['ruta']), 404);

        return Storage::disk('local')->response($archivo['ruta'], $archivo['nombre']);
    }

    public function subirInforme(Request $request, string $estudio): JsonResponse
    {
        $actual = DB::table('estudios')->where('id', $estudio)->first();
        abort_unless($actual && $actual->estado === 'REALIZADO', 404);
        $this->autorizarInforme($request, $actual);
        $data = $request->validate(['archivo' => ['required', 'file', 'max:20480', 'mimes:pdf,jpg,jpeg,png']]);
        $ruta = $data['archivo']->store("estudios/{$estudio}/informe", 'local');
        abort_unless($ruta, 500, 'No se pudo guardar el informe.');
        try {
            DB::transaction(function () use ($request, $estudio, $data, $ruta): void {
                $actual = DB::table('estudios')->where('id', $estudio)->lockForUpdate()->first();
                abort_unless($actual && $actual->estado === 'REALIZADO' && ! $actual->informe, 422, 'Este estudio ya no está pendiente de informe.');
                $this->autorizarInforme($request, $actual);
                $usuario = $request->user();
                DB::table('estudios')->where('id', $estudio)->update([
                    'informe' => json_encode(['ruta' => $ruta, 'nombre' => $data['archivo']->getClientOriginalName(), 'mime' => $data['archivo']->getMimeType()]),
                    'informado_por' => mb_substr(trim($usuario->nombres.' '.($usuario->apellidos ?? '')), 0, 120),
                    'estado' => 'INFORMADO', 'informado_en' => now(), 'updated_at' => now(),
                ]);
            });
        } catch (Throwable $error) {
            Storage::disk('local')->delete($ruta);
            throw $error;
        }
        app(SincronizarPortalEstudios::class)->estudio($estudio);

        return response()->json(['data' => $this->adjuntarContenido(DB::table('estudios')->find($estudio))]);
    }

    public function verInforme(Request $request, string $estudio): StreamedResponse
    {
        $actual = DB::table('estudios')->where('id', $estudio)->first();
        abort_unless($actual, 404);
        $this->autorizarLectura($request, $actual);
        $archivo = json_decode($actual->informe ?? 'null', true);
        abort_unless($archivo && isset($archivo['ruta']) && Storage::disk('local')->exists($archivo['ruta']), 404);

        return Storage::disk('local')->response($archivo['ruta'], $archivo['nombre']);
    }

    private const TIPOS = ['LABORATORIO', 'TOMOGRAFIA', 'ECOGRAFIA', 'ECOCARDIOGRAMA', 'RADIOGRAFIA'];

    private const ESTADOS = ['SOLICITADO', 'EN_PROCESO', 'REALIZADO', 'INFORMADO', 'ENTREGADO', 'CANCELADO'];

    public function index(Request $request, string $paciente): JsonResponse
    {
        $estudios = DB::table('estudios')->where('paciente_id', $paciente)->when($request->filled('tipo'), fn ($query) => $query->where('tipo', $request->string('tipo')))->latest('solicitado_en')->get()->map(fn (object $estudio) => $this->adjuntarContenido($estudio));

        return response()->json(['data' => $estudios]);
    }

    public function store(Request $request, string $paciente): JsonResponse
    {
        abort_unless(DB::table('pacientes')->where('id', $paciente)->exists(), 404);
        $data = $request->validate(['tipo' => ['required', Rule::in(self::TIPOS)], 'nombre' => ['required', 'string', 'max:180'], 'atencion_id' => ['nullable', 'uuid', Rule::exists('atenciones', 'id')], 'indicaciones' => ['nullable', 'string'], 'solicitado_por' => ['nullable', 'string', 'max:120'], 'estado_detalle' => ['nullable', 'string', 'max:50'], 'contenido' => ['nullable', 'array'], 'archivos' => ['nullable', 'array'], 'observaciones_tecnicas' => ['nullable', 'string'], 'orthanc_study_id' => ['nullable', 'string', 'max:100'], 'dicom_study_uid' => ['nullable', 'string', 'max:150']]);
        $id = (string) Str::uuid();
        $ahora = now();
        $tabla = $this->tabla($data['tipo']);
        DB::transaction(function () use ($data, $paciente, $id, $ahora, $tabla): void {
            DB::table('estudios')->insert(['id' => $id, 'paciente_id' => $paciente, 'atencion_id' => $data['atencion_id'] ?? null, 'codigo' => 'EST-'.strtoupper(Str::random(9)), 'tipo' => $data['tipo'], 'nombre' => $data['nombre'], 'estado' => 'SOLICITADO', 'estado_detalle' => $data['estado_detalle'] ?? null, 'indicaciones' => $data['indicaciones'] ?? null, 'solicitado_por' => $data['solicitado_por'] ?? null, 'solicitado_en' => $ahora, 'created_at' => $ahora, 'updated_at' => $ahora]);
            $detalle = ['id' => (string) Str::uuid(), 'estudio_id' => $id, 'contenido' => isset($data['contenido']) ? json_encode($data['contenido']) : null, 'archivos' => isset($data['archivos']) ? json_encode($data['archivos']) : null, 'observaciones_tecnicas' => $data['observaciones_tecnicas'] ?? null, 'created_at' => $ahora, 'updated_at' => $ahora];
            if ($data['tipo'] === 'TOMOGRAFIA') {
                $detalle['orthanc_study_id'] = $data['orthanc_study_id'] ?? null;
                $detalle['dicom_study_uid'] = $data['dicom_study_uid'] ?? null;
            }
            DB::table($tabla)->insert($detalle);
        });
        app(SincronizarPortalEstudios::class)->estudio($id);

        return response()->json(['data' => $this->adjuntarContenido(DB::table('estudios')->find($id))], 201);
    }

    public function actualizar(Request $request, string $estudio): JsonResponse
    {
        $actual = DB::table('estudios')->where('id', $estudio)->first();
        abort_unless($actual, 404);
        $data = $request->validate(['estado' => ['sometimes', Rule::in(array_diff(self::ESTADOS, ['INFORMADO']))], 'estado_detalle' => ['nullable', 'string', 'max:50'], 'contenido' => ['nullable', 'array'], 'archivos' => ['nullable', 'array'], 'observaciones_tecnicas' => ['nullable', 'string']]);
        $ahora = now();
        $cambios = collect($data)->only(['estado', 'estado_detalle'])->all();
        $cambios['updated_at'] = $ahora;
        if (($data['estado'] ?? null) === 'REALIZADO') {
            $cambios['realizado_en'] = $ahora;
        }
        if (($data['estado'] ?? null) === 'INFORMADO') {
            $cambios['informado_en'] = $ahora;
        }
        if (($data['estado'] ?? null) === 'ENTREGADO') {
            $cambios['entregado_en'] = $ahora;
        }
        DB::transaction(function () use ($actual, $estudio, $data, $cambios, $ahora): void {
            DB::table('estudios')->where('id', $estudio)->update($cambios);
            if (array_key_exists('contenido', $data) || array_key_exists('archivos', $data) || array_key_exists('observaciones_tecnicas', $data)) {
                DB::table($this->tabla($actual->tipo))->where('estudio_id', $estudio)->update(array_filter(['contenido' => array_key_exists('contenido', $data) ? json_encode($data['contenido']) : null, 'archivos' => array_key_exists('archivos', $data) ? json_encode($data['archivos']) : null, 'observaciones_tecnicas' => $data['observaciones_tecnicas'] ?? null, 'updated_at' => $ahora], fn ($valor, $clave) => $clave === 'updated_at' || $valor !== null, ARRAY_FILTER_USE_BOTH));
            }
        });
        app(SincronizarPortalEstudios::class)->estudio($estudio);

        return response()->json(['data' => $this->adjuntarContenido(DB::table('estudios')->find($estudio))]);
    }

    private function tabla(string $tipo): string
    {
        return 'estudios_'.strtolower($tipo);
    }

    private function asignados(Request $request): Builder
    {
        $usuario = $request->user();
        abort_unless($usuario, 401);
        $consulta = DB::table('estudios');
        if (! app(AccesoCompartido::class)->esAdministrador($usuario->id)) {
            $consulta->whereIn('estudios.medico_informante_id', $this->perfilesMedicos($usuario->id));
        }

        return $consulta;
    }

    /** @return list<string> */
    private function perfilesMedicos(string $usuarioId): array
    {
        return DB::connection('usuarios')->table('profesionales')->where('usuario_id', $usuarioId)->where('activo', true)->where('tipo', 'Médico/a')->pluck('id')->all();
    }

    private function autorizarInforme(Request $request, object $estudio): void
    {
        $usuario = $request->user();
        abort_unless($usuario, 401);
        abort_unless(app(AccesoCompartido::class)->esAdministrador($usuario->id)
            || in_array($estudio->medico_informante_id, $this->perfilesMedicos($usuario->id), true), 403, 'Solo el médico asignado puede subir el informe de este estudio.');
    }

    private function autorizarLectura(Request $request, object $estudio): void
    {
        $usuario = $request->user();
        abort_unless($usuario, 401);
        $acceso = app(AccesoCompartido::class);
        if ($acceso->esAdministrador($usuario->id)) {
            return;
        }
        $perfiles = $this->perfilesMedicos($usuario->id);
        if ($perfiles !== []) {
            abort_unless(in_array($estudio->medico_informante_id, $perfiles, true), 403, 'Este estudio está asignado a otro médico.');

            return;
        }
        $acceso->exigir($usuario->id, 'IMAGENOLOGIA_VER');
    }

    private function adjuntarContenido(object $estudio): object
    {
        $detalle = DB::table($this->tabla($estudio->tipo))->where('estudio_id', $estudio->id)->first();
        $estudio->contenido = $detalle ? json_decode($detalle->contenido ?? 'null', true) : null;
        $estudio->archivos = $detalle ? json_decode($detalle->archivos ?? '[]', true) : [];
        $estudio->observaciones_tecnicas = $detalle->observaciones_tecnicas ?? null;
        if ($estudio->tipo === 'TOMOGRAFIA' && $detalle) {
            $estudio->orthanc_study_id = $detalle->orthanc_study_id;
            $estudio->dicom_study_uid = $detalle->dicom_study_uid;
        }

        return $estudio;
    }
}
