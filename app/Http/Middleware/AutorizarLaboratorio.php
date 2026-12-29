<?php

namespace App\Http\Middleware;

use App\Flows\Autenticacion\AccesoCompartido;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AutorizarLaboratorio
{
    public function __construct(private AccesoCompartido $acceso) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $operacion = 'leer'): Response
    {
        abort_unless($request->user(), 401);
        $request->attributes->set('laboratorioCompleto', true);
        if ($this->acceso->esAdministrador($request->user()->id)) {
            return $next($request);
        }
        $permisos = $this->acceso->permisos($request->user()->id);
        $request->attributes->set('laboratorioCompleto', (bool) array_intersect(['LABORATORIO_VER', 'LABORATORIO_INFORMAR'], $permisos));
        $request->attributes->set('laboratorioClinico', (bool) array_intersect(['CONSULTAS_ATENDER', 'INTERNACION_VER', 'INTERNACION_GESTIONAR'], $permisos));
        $permitidos = match ($operacion) {
            'configurar', 'importar' => [],
            'informar' => ['LABORATORIO_INFORMAR'],
            'solicitar' => ['CONSULTAS_ATENDER', 'INTERNACION_GESTIONAR', 'RECEPCION_CITAS_GESTIONAR', 'RECEPCION_CAJA_VER', 'LABORATORIO_INFORMAR'],
            default => ['LABORATORIO_VER', 'LABORATORIO_INFORMAR', 'CONSULTAS_ATENDER', 'INTERNACION_VER', 'INTERNACION_GESTIONAR', 'SIGNOS_VITALES_REGISTRAR', 'RECEPCION_CITAS_GESTIONAR', 'RECEPCION_CAJA_VER'],
        };
        abort_unless(array_intersect($permitidos, $permisos), 403, 'No tienes permiso para esta operación de laboratorio.');

        return $next($request);
    }
}
