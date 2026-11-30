<?php

namespace App\Flows\Atenciones;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AgendaMedica
{
    /** @return list<array<string, mixed>> */
    public function horarios(string $profesionalId): array
    {
        app(ProfesionalesCompartidos::class)->buscar($profesionalId, 'Médico/a');

        return DB::connection('usuarios')->table('horarios_profesionales as h')
            ->join('profesionales as p', 'p.id', '=', 'h.profesional_id')
            ->join('sucursales_inventario as s', 's.id', '=', 'h.sucursal_id')
            ->join('consultorios as c', 'c.id', '=', 'h.consultorio_id')
            ->where('p.id', $profesionalId)->where('p.activo', true)->where('s.activo', true)->where('c.activo', true)
            ->whereColumn('c.sucursal_id', 's.id')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('sucursal_usuario as su')->whereColumn('su.usuario_id', 'p.usuario_id')->whereColumn('su.sucursal_id', 's.id'))
            ->orderBy('h.dia_semana')->orderBy('h.hora_inicio')
            ->get(['h.dia_semana', 'h.hora_inicio', 'h.hora_fin', 's.id as sucursal_id', 's.nombre as sucursal', 'c.id as consultorio_id', 'c.nombre as consultorio'])
            ->map(fn (object $horario): array => ['dia_semana' => (int) $horario->dia_semana,
                'hora_inicio' => substr($horario->hora_inicio, 0, 5), 'hora_fin' => substr($horario->hora_fin, 0, 5),
                'sucursal_id' => (int) $horario->sucursal_id, 'sucursal' => $horario->sucursal,
                'consultorio_id' => (int) $horario->consultorio_id, 'consultorio' => $horario->consultorio])->all();
    }

    public function resolver(?string $id, string $nombre): object
    {
        if (! $id) {
            $candidatos = DB::connection('usuarios')->table('profesionales')->where('activo', true)->where('tipo', 'Médico/a')
                ->whereRaw("LOWER(TRIM(nombres || ' ' || apellidos)) = ?", [mb_strtolower(trim($nombre))])->limit(2)->pluck('id');
            if ($candidatos->count() !== 1) {
                throw ValidationException::withMessages(['profesional_id' => 'Selecciona un médico activo del catálogo.']);
            }
            $id = $candidatos->first();
        }

        return app(ProfesionalesCompartidos::class)->buscar($id, 'Médico/a');
    }

    /** @param array<string, mixed> $datos @return array<string, mixed> */
    public function validar(array $datos): array
    {
        $horarios = $this->horarios($datos['profesional_id']);
        if ($horarios === []) {
            throw ValidationException::withMessages(['hora' => 'El médico no tiene horarios de atención activos. Regístralos antes de agendar consultas.']);
        }
        $dia = Carbon::parse($datos['fecha'], 'America/La_Paz')->isoWeekday();
        foreach ($horarios as $horario) {
            if ($horario['dia_semana'] === $dia && $datos['hora'] >= $horario['hora_inicio'] && $datos['hora'] < $horario['hora_fin']
                && (! isset($datos['sucursal_id']) || (int) $datos['sucursal_id'] === $horario['sucursal_id'])
                && (! isset($datos['consultorio_id']) || (int) $datos['consultorio_id'] === $horario['consultorio_id'])) {
                return $horario;
            }
        }
        throw ValidationException::withMessages(['hora' => 'La fecha y hora seleccionadas están fuera del horario de atención del médico en esa sucursal y consultorio.']);
    }
}
