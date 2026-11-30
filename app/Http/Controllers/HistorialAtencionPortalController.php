<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class HistorialAtencionPortalController extends Controller
{
    public function __invoke(Request $request, string $paciente): JsonResponse
    {
        $token = (string) config('services.perfil_signos_token');
        abort_unless($token !== '' && hash_equals($token, (string) $request->bearerToken()), 401);
        abort_unless(DB::table('pacientes')->where('id', $paciente)->exists(), 404);

        $atenciones = DB::table('atenciones')->where('paciente_id', $paciente)
            ->whereNotIn('estado', ['cancelada', 'anulada'])
            ->get(['id', 'tipo', 'iniciada_en', 'finalizada_en', 'estado'])
            ->map(fn (object $atencion): array => $this->presentar(
                'atencion-'.$atencion->id, $atencion->tipo, $atencion->iniciada_en,
                $atencion->finalizada_en, $atencion->estado,
            ));

        $estancias = DB::table('estancias_atencion as e')->join('atenciones as a', 'a.id', '=', 'e.atencion_id')
            ->where('a.paciente_id', $paciente)->whereNotIn('a.estado', ['cancelada', 'anulada'])
            ->where('e.estado', '<>', 'CANCELADA')->whereRaw('LOWER(e.area) <> LOWER(a.tipo)')
            ->get(['e.id', 'e.area', 'e.ingresada_en', 'e.egresada_en', 'e.estado'])
            ->map(fn (object $estancia): array => $this->presentar(
                'estancia-'.$estancia->id, $estancia->area, $estancia->ingresada_en,
                $estancia->egresada_en, $estancia->estado,
            ));

        $consultas = DB::table('citas as c')->join('atenciones_consulta as a', 'a.cita_id', '=', 'c.id')
            ->where('c.paciente_id', $paciente)->where('c.estado', '<>', 'cancelada')
            ->get(['c.id', 'c.tipo', 'c.doctor', 'c.especialidad', 'a.created_at', 'a.finalizada_en'])
            ->map(fn (object $consulta): array => $this->presentar(
                'cita-'.$consulta->id, $consulta->tipo, $consulta->created_at,
                $consulta->finalizada_en, $consulta->finalizada_en ? 'finalizada' : 'en_curso',
                $consulta->especialidad, $consulta->doctor,
            ));

        return response()->json(['data' => $atenciones->concat($estancias)->concat($consultas)
            ->sortByDesc('fecha')->values()->all()])->header('Cache-Control', 'private, no-store');
    }

    /** @return array{id: string, tipo: string, fecha: string, finalizadaEn: ?string, estado: string, servicio: ?string, medico: ?string} */
    private function presentar(string $id, string $tipo, string $fecha, ?string $fin, string $estado, ?string $servicio = null, ?string $medico = null): array
    {
        $tipo = strtolower($tipo);
        $tipo = $tipo === 'consultorio' ? 'consulta' : $tipo;
        $servicios = [
            'consulta' => 'Consulta externa', 'reconsulta' => 'Reconsulta', 'emergencia' => 'Emergencias',
            'internacion' => 'Internación', 'terapia_intensiva' => 'Terapia intensiva',
            'quirofano' => 'Quirófano', 'recuperacion' => 'Recuperación',
        ];

        return [
            'id' => $id, 'tipo' => isset($servicios[$tipo]) ? $tipo : 'otra',
            'fecha' => Carbon::parse($fecha, config('app.timezone'))->toIso8601String(),
            'finalizadaEn' => $fin ? Carbon::parse($fin, config('app.timezone'))->toIso8601String() : null,
            'estado' => $fin || in_array(strtolower($estado), ['finalizada', 'cerrada', 'alta', 'atendida'], true) ? 'finalizada' : 'en_curso',
            'servicio' => $servicio ?: ($servicios[$tipo] ?? 'Otra atención'), 'medico' => $medico,
        ];
    }
}
