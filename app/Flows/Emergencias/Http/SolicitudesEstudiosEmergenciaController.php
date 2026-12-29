<?php

namespace App\Flows\Emergencias\Http;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Flows\Laboratorio\OperacionLaboratorio;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SolicitudesEstudiosEmergenciaController extends Controller
{
    private function autorizar(Request $request, string $area, AccesoCompartido $acceso, bool $escribir = false): void
    {
        if ($area === 'laboratorio' && ($acceso->esAdministrador($request->user()->id) || (! $escribir && in_array('LABORATORIO_INFORMAR', $acceso->permisos($request->user()->id), true)))) {
            return;
        }
        $acceso->exigir($request->user()->id, ($area === 'laboratorio' ? 'LABORATORIO_' : 'IMAGENOLOGIA_').($escribir ? 'INFORMAR' : 'VER'));
    }

    public function index(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        $datos = $request->validate(['area' => ['required', 'in:laboratorio,imagenologia'], 'estado' => ['nullable', 'in:pendiente,recibida,todas'], 'page' => ['nullable', 'integer', 'min:1']]);
        $this->autorizar($request, $datos['area'], $acceso);
        $consulta = DB::table('solicitudes_estudios_emergencia as s')->join('emergencias as e', 'e.id', '=', 's.emergencia_id')
            ->join('atenciones as a', 'a.id', '=', 'e.atencion_id')->leftJoin('pacientes as p', 'p.id', '=', 'a.paciente_id')
            ->where('s.area', $datos['area'])->when(($datos['estado'] ?? 'pendiente') !== 'todas', fn ($query) => $query->where('s.estado', $datos['estado'] ?? 'pendiente'))
            ->orderByDesc('s.created_at')->orderBy('s.id')->select(['s.*', 'e.datos_ingreso', 'e.identidad_provisional', 'p.nombres', 'p.apellido_paterno', 'p.apellido_materno', 'p.ci']);
        $pagina = $consulta->paginate(10);
        $pagina->through(function (object $fila): array {
            $ingreso = json_decode($fila->datos_ingreso ?? '{}', true) ?: [];
            $identidad = $ingreso['identidad'] ?? json_decode($fila->identidad_provisional ?? '{}', true) ?: [];

            return ['id' => $fila->id, 'emergenciaId' => $fila->emergencia_id, 'ordenId' => $fila->orden_id,
                'paciente' => trim(($fila->nombres ?? '').' '.($fila->apellido_paterno ?? '').' '.($fila->apellido_materno ?? '')) ?: (trim(($identidad['nombres'] ?? '').' '.($identidad['apellidos'] ?? '')) ?: 'Paciente sin identificar'),
                'ci' => $fila->ci ?: ($identidad['documento'] ?? ''), 'cubiculo' => $ingreso['cubiculo'] ?? '', 'area' => $fila->area, 'estado' => $fila->estado,
                'titulo' => $fila->titulo, 'indicaciones' => $fila->indicaciones, 'estudios' => json_decode($fila->estudios, true), 'medico' => $fila->solicitante,
                'fecha' => $fila->created_at, 'recibidaEn' => $fila->recibida_en];
        });

        return response()->json($pagina)->header('Cache-Control', 'no-store');
    }

    public function recibir(Request $request, string $solicitud, AccesoCompartido $acceso, OperacionLaboratorio $laboratorio): JsonResponse
    {
        $referencia = DB::table('solicitudes_estudios_emergencia')->where('id', $solicitud)->first() ?? abort(404);
        $this->autorizar($request, $referencia->area, $acceso, true);
        DB::transaction(function () use ($request, $referencia, $laboratorio): void {
            $emergencia = DB::table('emergencias')->where('id', $referencia->emergencia_id)->lockForUpdate()->first() ?? abort(404);
            $fila = DB::table('solicitudes_estudios_emergencia')->where('id', $referencia->id)->lockForUpdate()->first() ?? abort(404);
            if ($fila->area === 'laboratorio' && ! DB::table('laboratorio_solicitudes')->where('id', $fila->id)->exists()) {
                $atencion = DB::table('atenciones')->where('id', $emergencia->atencion_id)->first();
                $paciente = $atencion->paciente_id ? DB::table('pacientes')->where('id', $atencion->paciente_id)->first() : null;
                $ingreso = json_decode($emergencia->datos_ingreso ?? '{}', true) ?: [];
                $identidad = $ingreso['identidad'] ?? json_decode($emergencia->identidad_provisional ?? '{}', true) ?: [];
                $nombre = trim(($paciente->nombres ?? '').' '.($paciente->apellido_paterno ?? '').' '.($paciente->apellido_materno ?? '')) ?: (trim(($identidad['nombres'] ?? '').' '.($identidad['apellidos'] ?? '')) ?: 'Paciente sin identificar');
                $catalogo = $laboratorio->catalogo();
                $estudios = [];
                foreach (json_decode($fila->estudios, true) as $indice => $estudio) {
                    $tipo = collect($catalogo['tipos'])->first(fn (array $t): bool => $t['id'] === ($estudio['id'] ?? '') || mb_strtolower($t['nombre']) === mb_strtolower($estudio['nombre'] ?? ''));
                    $estudios[] = ['id' => $tipo['id'] ?? ($estudio['id'] ?? $fila->id.'-'.$indice), 'nombre' => $tipo['nombre'] ?? ($estudio['nombre'] ?? $fila->titulo)];
                }
                $laboratorio->crear(['id' => $fila->id, 'pacienteId' => $atencion->paciente_id, 'paciente' => $nombre,
                    'ci' => $paciente->ci ?? ($identidad['documento'] ?? '') ?: 'SIN-DOCUMENTO:'.$emergencia->id,
                    'medico' => $fila->solicitante, 'consultaId' => 'emergencia-'.$emergencia->id, 'origen' => 'ambulatorio',
                    'estudios' => $estudios ?: [['id' => $fila->id, 'nombre' => $fila->titulo]], 'indicaciones' => $fila->indicaciones ?? ''], $fila->solicitante);
            }
            if ($fila->estado === 'recibida') {
                return;
            }
            abort_unless($fila->estado === 'pendiente', 409, 'La solicitud ya no está pendiente.');
            $ingreso = json_decode($emergencia->datos_ingreso ?? '{}', true) ?: [];
            foreach ($ingreso['ordenes'] ?? [] as $indice => $orden) {
                if (($orden['id'] ?? null) === $fila->orden_id) {
                    $ingreso['ordenes'][$indice]['areaDestino'] = $fila->area;
                    $ingreso['ordenes'][$indice]['estadoSolicitud'] = 'recibida';
                }
            }
            DB::table('emergencias')->where('id', $emergencia->id)->update(['datos_ingreso' => json_encode($ingreso, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            DB::table('solicitudes_estudios_emergencia')->where('id', $fila->id)->update(['estado' => 'recibida', 'recibida_por' => $request->user()->id, 'recibida_en' => now(), 'updated_at' => now()]);
        }, 3);

        return response()->json(['message' => 'Solicitud recibida por el área. No se agregó ningún cargo adicional.']);
    }
}
