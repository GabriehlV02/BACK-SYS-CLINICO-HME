<?php

namespace App\Flows\Pacientes;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EstaturaPaciente
{
    public function esEstatura(string $id, string $nombre = ''): bool
    {
        return in_array(Str::lower(Str::ascii($id)), ['estatura', 'altura', 'talla'], true)
            || in_array(Str::lower(Str::ascii(trim($nombre))), ['estatura', 'altura', 'talla'], true);
    }

    /** @param array<int, array<string, mixed>> $tomas @return array<string, string>|null */
    public function buscar(?string $pacienteId, ?string $nacimiento, array $tomas = [], ?string $fecha = null): ?array
    {
        if ($pacienteId) {
            $nacimiento = DB::table('pacientes')->where('id', $pacienteId)->value('fecha_nacimiento') ?? $nacimiento;
        }
        if (! $nacimiento) {
            return null;
        }
        $zona = 'America/La_Paz';
        $momento = $fecha ? CarbonImmutable::parse($fecha, $zona)->setTimezone($zona) : CarbonImmutable::now($zona);
        $nacio = CarbonImmutable::parse($nacimiento, $zona)->startOfDay();
        $desde = $nacio->addYears(18);
        $hasta = $nacio->addYears(61);
        if ($momento->lessThan($desde) || $momento->greaterThanOrEqualTo($hasta)) {
            return null;
        }
        if ($pacienteId) {
            $valoraciones = DB::table('valoraciones_signos_vitales as v')->join('citas as c', 'c.id', '=', 'v.cita_id')
                ->where('c.paciente_id', $pacienteId)->where('v.created_at', '>=', $desde)->where('v.created_at', '<', $hasta)
                ->get(['v.id', 'v.mediciones', 'v.created_at']);
            foreach ($valoraciones as $valoracion) {
                $tomas[] = ['id' => 'consulta-'.$valoracion->id, 'fecha' => $valoracion->created_at,
                    'mediciones' => json_decode($valoracion->mediciones, true, 512, JSON_THROW_ON_ERROR)];
            }
            $emergencias = DB::table('emergencias as e')->join('atenciones as a', 'a.id', '=', 'e.atencion_id')
                ->where('a.paciente_id', $pacienteId)->where('a.tipo', 'emergencia')->get(['e.datos_ingreso']);
            foreach ($emergencias as $emergencia) {
                $tomas = [...$tomas, ...(json_decode($emergencia->datos_ingreso ?? '[]', true, 512, JSON_THROW_ON_ERROR)['signos'] ?? [])];
            }
        }
        $candidatas = [];
        foreach ($tomas as $toma) {
            if (empty($toma['fecha'])) {
                continue;
            }
            $tomada = CarbonImmutable::parse($toma['fecha'], config('app.timezone'))->setTimezone($zona);
            if ($tomada->lessThan($desde) || $tomada->greaterThanOrEqualTo($hasta) || $tomada->greaterThan(CarbonImmutable::now($zona))) {
                continue;
            }
            $mediciones = $toma['mediciones'] ?? [];
            foreach ($toma['valores'] ?? [] as $id => $valor) {
                if (! collect($mediciones)->contains('id', $id)) {
                    $mediciones[] = ['id' => $id, 'valor' => $valor, 'unidad' => 'cm'];
                }
            }
            foreach ($mediciones as $medicion) {
                $valor = str_replace(',', '.', trim((string) ($medicion['valor'] ?? '')));
                $unidad = Str::lower(trim($medicion['unidad'] ?? 'cm'));
                if (! $this->esEstatura((string) ($medicion['id'] ?? ''), $medicion['nombre'] ?? '')
                    || ! is_numeric($valor) || ! is_finite((float) $valor) || (float) $valor <= 0
                    || ! in_array($unidad, ['cm', 'm'], true) || ($medicion['reutilizada'] ?? false)) {
                    continue;
                }
                $candidatas[] = ['id' => (string) $medicion['id'], 'valor' => (string) ((float) $valor * ($unidad === 'm' ? 100 : 1)),
                    'unidad' => 'cm', 'fecha' => $tomada->toIso8601String()];
            }
        }
        usort($candidatas, fn (array $a, array $b): int => CarbonImmutable::parse($a['fecha']) <=> CarbonImmutable::parse($b['fecha']));

        return $candidatas[0] ?? null;
    }
}
