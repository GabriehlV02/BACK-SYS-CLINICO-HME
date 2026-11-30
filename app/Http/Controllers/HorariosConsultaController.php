<?php

namespace App\Http\Controllers;

use App\Flows\Atenciones\AgendaMedica;
use Illuminate\Http\JsonResponse;

class HorariosConsultaController extends Controller
{
    public function __invoke(string $profesional, AgendaMedica $agenda): JsonResponse
    {
        return response()->json(['data' => $agenda->horarios($profesional), 'zona_horaria' => 'America/La_Paz']);
    }
}
