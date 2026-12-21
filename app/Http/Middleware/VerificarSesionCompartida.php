<?php

namespace App\Http\Middleware;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Http\Controllers\ActivosEmergenciasController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerificarSesionCompartida
{
    public function __construct(private AccesoCompartido $acceso) {}

    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $this->acceso->verificar($request->bearerToken());
        if ($this->acceso->roles($usuario->id)->where('r.codigo', 'ALMACEN_FARMACIA')->exists()) {
            $sesion = in_array($request->path(), ['api/session', 'api/logout', 'api/cambiar-contrasena'], true);
            $consulta = $request->isMethod('GET') && $request->is(
                'api/farmacia/tomi/sucursales', 'api/farmacia/tomi/sucursales/*',
                'api/v1/farmacia/almacen/existencias', 'api/v1/farmacia/medicamentos/opciones',
            );
            $registro = $request->isMethod('POST') && $request->is(
                'api/v1/farmacia/medicamentos', 'api/v1/farmacia/medicamentos/catalogos/presentaciones',
                'api/v1/farmacia/medicamentos/catalogos/familias',
            );
            $edicion = in_array($request->method(), ['GET', 'PUT'], true) && preg_match('#^api/v1/farmacia/medicamentos/[0-9]+$#', $request->path());
            abort_unless($sesion || $consulta || $registro || $edicion, 403, 'Esta cuenta solo tiene acceso al almacén de Farmacia.');
        }
        $soloInventario = $this->acceso->roles($usuario->id)
            ->where('r.codigo', 'INVENTARIO_ESTERILIZACION')->exists();
        if ($soloInventario && ! in_array($request->path(), ['api/session', 'api/logout', 'api/cambiar-contrasena'], true) && ! $request->is('api/v1/instrumental', 'api/v1/instrumental/*')) {
            abort(403, 'Esta cuenta solo tiene acceso al inventario de esterilizacion.');
        }
        $soloActivos = $this->acceso->roles($usuario->id)->where('r.codigo', 'REGISTRO_ACTIVOS_FIJOS')->exists();
        if ($soloActivos) {
            abort_unless(
                $request->route()?->getControllerClass() === ActivosEmergenciasController::class
                    || in_array($request->path(), ['api/session', 'api/logout', 'api/cambiar-contrasena'], true),
                403,
                'Esta cuenta solo tiene acceso al inventario de activos fijos.',
            );
            $request->attributes->set('solo_activos_fijos', true);
        }
        $request->setUserResolver(fn () => $usuario);

        return $next($request);
    }
}
