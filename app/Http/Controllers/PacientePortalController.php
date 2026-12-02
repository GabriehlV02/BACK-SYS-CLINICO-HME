<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PacientePortalController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $token = (string) config('services.perfil_signos_token');
        abort_unless($token !== '' && hash_equals($token, (string) $request->bearerToken()), 401);
        $datos = $request->validate(['ci' => ['required', 'string', 'regex:/^[0-9]{5,12}$/']]);
        $pacientes = DB::table('pacientes')->where('ci', $datos['ci'])->limit(2)->get();
        abort_unless($pacientes->count() === 1, 404);
        $paciente = $pacientes->first();
        $habilitado = DB::table('registros_admision_paciente')->where('paciente_id', $paciente->id)
            ->orderByDesc('created_at')->value('habilitado');
        abort_if($habilitado === false || $habilitado === 0, 404);

        return response()->json(['data' => [
            'paciente_clinico_id' => $paciente->id,
            'documento' => $paciente->ci,
            'nombres' => $paciente->nombres,
            'apellidos' => trim($paciente->apellido_paterno.' '.$paciente->apellido_materno),
            'fecha_nacimiento' => $paciente->fecha_nacimiento,
            'telefono' => $paciente->telefono,
            'direccion' => implode(', ', array_filter([$paciente->ciudad, $paciente->zona_barrio, $paciente->direccion_domicilio])),
        ]])->header('Cache-Control', 'private, no-store');
    }
}
