<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class EstudiosPacientePortalController extends Controller
{
    private const TIPOS = ['RADIOGRAFIA', 'TOMOGRAFIA', 'ECOGRAFIA', 'ECOCARDIOGRAMA'];

    private function autorizar(Request $request): void
    {
        $token = (string) config('services.perfil_signos_token');
        abort_unless($token !== '' && hash_equals($token, (string) $request->bearerToken()), 401);
    }

    public function index(Request $request, string $paciente): JsonResponse
    {
        $this->autorizar($request);
        $persona = DB::table('pacientes')->where('id', $paciente)->first() ?? abort(404);
        $estudios = DB::table('estudios')->where('paciente_id', $paciente)->whereIn('tipo', self::TIPOS)
            ->whereIn('estado', ['REALIZADO', 'INFORMADO', 'ENTREGADO'])->orderByDesc('realizado_en')->orderByDesc('solicitado_en')->get();
        $detalles = [];
        foreach (self::TIPOS as $tipo) {
            $ids = $estudios->where('tipo', $tipo)->pluck('id');
            $detalles[$tipo] = $ids->isEmpty() ? collect() : DB::table('estudios_'.strtolower($tipo))->whereIn('estudio_id', $ids)->get()->keyBy('estudio_id');
        }
        $data = $estudios->map(function (object $estudio) use ($persona, $detalles): array {
            $detalle = $detalles[$estudio->tipo]->get($estudio->id);
            $archivos = json_decode($detalle->archivos ?? '[]', true) ?: [];
            $archivo = collect($archivos)->last(fn (array $fila): bool => in_array($fila['tipo'] ?? null, ['imagen', 'orthanc'], true));
            $contenido = json_decode($detalle->contenido ?? '{}', true) ?: [];

            return ['id' => $estudio->id, 'paciente' => trim($persona->nombres.' '.$persona->apellido_paterno.' '.$persona->apellido_materno),
                'patientId' => $persona->ci, 'descripcion' => $estudio->nombre,
                'fechaEstudio' => Carbon::parse($estudio->realizado_en ?? $estudio->solicitado_en)->timezone('America/La_Paz')->format('Ymd'),
                'accessionNumber' => $estudio->codigo, 'modalidades' => [$estudio->tipo], 'piezas' => $contenido['regiones'] ?? [], 'cantidadSeries' => 0,
                'orthancId' => ($archivo['tipo'] ?? null) === 'orthanc' ? ($archivo['orthanc_id'] ?? null) : ($detalle->orthanc_study_id ?? null),
                'archivoDisponible' => $archivo !== null || ! empty($detalle->orthanc_study_id), 'archivoMime' => $archivo['mime'] ?? null,
                'estado' => $estudio->estado, 'informeDisponible' => ! empty($estudio->informe)];
        });

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function archivo(Request $request, string $paciente, string $estudio, string $recurso): Response
    {
        $this->autorizar($request);
        $fila = DB::table('estudios')->where('id', $estudio)->where('paciente_id', $paciente)->whereIn('tipo', self::TIPOS)
            ->whereIn('estado', ['REALIZADO', 'INFORMADO', 'ENTREGADO'])->first() ?? abort(404);
        if ($recurso === 'informe') {
            $archivo = json_decode($fila->informe ?? '{}', true);
        } else {
            $detalle = DB::table('estudios_'.strtolower($fila->tipo))->where('estudio_id', $estudio)->first();
            $archivo = collect(json_decode($detalle->archivos ?? '[]', true) ?: [])->last(fn (array $item): bool => ($item['tipo'] ?? null) === 'imagen');
        }
        abort_unless(is_array($archivo) && ! empty($archivo['ruta']) && Storage::disk('local')->exists($archivo['ruta']), 404, 'El archivo todavía no está disponible.');

        return Storage::disk('local')->response($archivo['ruta'], $archivo['nombre'] ?? 'estudio', ['Cache-Control' => 'private, no-store']);
    }
}
