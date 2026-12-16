<?php

namespace App\Flows\Autenticacion\Http;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Flows\Usuarios\Services\RegistrarAccionAuditoria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class HuellasController
{
    public function reto(Request $request, Biometria $biometria): JsonResponse
    {
        return response()->json($biometria->reto('login-clinico', $request->header('X-HME-Origin', '')))->header('Cache-Control', 'no-store');
    }

    public function login(Request $request, Biometria $biometria, AccesoCompartido $acceso, RegistrarAccionAuditoria $auditoria): JsonResponse
    {
        $datos = $request->validate(['datos' => 'required|string|max:8192', 'firma' => 'required|string|size:64']);
        $captura = $biometria->verificar($datos, 'login-clinico');

        return Cache::lock('biometria-login:'.$captura['id'], 10)->block(3, function () use ($captura, $request, $biometria, $acceso, $auditoria): JsonResponse {
            $biometria->consumir($captura);
            $db = $acceso->conexion();
            $id = $db->table('usuario_huellas')->where('estacion', $captura['estacion'])
                ->where('identidad', $captura['identidad'])->where('dedo', $captura['dedo'])->value('usuario_id');
            $usuario = $id ? $db->table('usuarios_sistema')->where('id', $id)->first() : null;
            abort_unless($usuario && $acceso->permitido($usuario), 401, 'Huella no registrada o acceso clínico no habilitado.');
            $auditoria->registrar((string) $usuario->id, 'usuarios', 'Inició sesión con huella', 'POST', 'api/biometria/login', $request->ip());

            return response()->json($acceso->emitir($usuario))->header('Cache-Control', 'no-store');
        });
    }
}
