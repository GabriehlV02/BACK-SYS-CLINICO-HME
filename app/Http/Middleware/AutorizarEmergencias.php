<?php

namespace App\Http\Middleware;

use App\Flows\Autenticacion\AccesoCompartido;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AutorizarEmergencias
{
    public function __construct(private AccesoCompartido $acceso) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $ambito = 'emergencias'): Response
    {
        abort_unless($request->user(), 401);
        if ($request->is('api/emergencias/solicitudes-estudios', 'api/emergencias/solicitudes-estudios/*')) {
            return $next($request);
        }
        $permisos = ['CONSULTAS_ATENDER', 'SIGNOS_VITALES_REGISTRAR', 'RECEPCION_CITAS_GESTIONAR', 'RECEPCION_CAJA_VER'];
        if ($ambito === 'internacion') {
            $permisos = ['INTERNACION_GESTIONAR', 'SIGNOS_VITALES_REGISTRAR', 'CONSULTAS_ATENDER'];
            if ($request->isMethod('GET')) {
                $permisos = [...$permisos, 'INTERNACION_VER', 'FARMACIA_GESTIONAR'];
            }
        }
        if ($ambito === 'recepcion-internacion') {
            $permisos = ['RECEPCION_CITAS_GESTIONAR', 'RECEPCION_CAJA_VER'];
        }
        foreach ($permisos as $permiso) {
            try {
                $this->acceso->exigir($request->user()->id, $permiso);

            } catch (HttpException $error) {
                if ($error->getStatusCode() !== 403) {
                    throw $error;
                }

                continue;
            }

            return $next($request);
        }
        abort(403, $ambito === 'emergencias'
            ? 'No tienes permiso para gestionar la atención de Emergencias.'
            : 'No tienes permiso para gestionar la internación.');
    }
}
