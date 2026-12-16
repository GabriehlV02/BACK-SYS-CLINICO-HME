<?php

namespace App\Flows\Inventario;

use Illuminate\Support\Facades\DB;

class AlmacenesServicios
{
    public const AREAS = ['triaje-ambulatorio', 'emergencias', 'internacion', 'uci', 'quirofano', 'ambulancia'];

    public function asignado(string $area): ?int
    {
        $servicio = match ($area) {
            'triaje-ambulatorio' => 'consulta-ambulatoria',
            'uci' => 'terapia-intensiva',
            default => $area,
        };
        $id = DB::table('servicios_atencion_signos')->where('id', $servicio)->value('almacen_id');

        return $id === null ? null : (int) $id;
    }
}
