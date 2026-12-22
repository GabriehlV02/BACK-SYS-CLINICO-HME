<?php

namespace App\Flows\Farmacia\Http;

use App\Flows\Autenticacion\AccesoCompartido;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReporteVentasFarmaciaController
{
    public function __invoke(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        $datos = $request->validate([
            'fecha_desde' => ['required', 'date_format:Y-m-d'],
            'fecha_hasta' => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_desde'],
        ]);
        $db = $acceso->conexion();
        $autorizado = $db->table('rol_usuario as ru')
            ->join('roles as r', 'r.id', '=', 'ru.rol_id')
            ->join('rol_sistema as rs', 'rs.rol_id', '=', 'r.id')
            ->join('sistemas as s', 's.id', '=', 'rs.sistema_id')
            ->join('permiso_rol as pr', 'pr.rol_id', '=', 'r.id')
            ->join('permisos as p', 'p.id', '=', 'pr.permiso_id')
            ->where('ru.usuario_id', $request->user()->id)
            ->where('r.activo', true)->where('s.activo', true)->where('s.codigo', 'CONTABLE')
            ->whereColumn('p.sistema_id', 's.id')->where('p.activo', true)->where('p.codigo', 'VENTAS_VER')
            ->exists();
        abort_unless($autorizado, 403, 'No tienes permiso para consultar las ventas.');

        $ventas = $db->table('carritos_venta as v')
            ->leftJoin('clientes as c', 'c.id', '=', 'v.cliente_id')
            ->where('v.estado', 'COMPLETADA')->where(function ($query): void {
                $query->where('v.observaciones', 'Origen: farmacia')
                    ->orWhere(function ($legacy): void {
                        $legacy->where('v.observaciones', 'Origen: recepción clínica')
                            ->whereExists(fn ($caja) => $caja->selectRaw('1')->from('cajas as caja_farmacia')->whereColumn('caja_farmacia.id', 'v.caja_id')->whereRaw('UPPER(caja_farmacia.nombre) LIKE ?', ['%FARMACIA%']))
                            ->whereNotExists(fn ($detalle) => $detalle->selectRaw('1')->from('carrito_venta_detalles as ds')->whereColumn('ds.carrito_venta_id', 'v.id')->where('ds.tipo_item', 'Servicio'));
                    });
            })
            ->whereDate('v.cobrada_en', '>=', $datos['fecha_desde'])
            ->whereDate('v.cobrada_en', '<=', $datos['fecha_hasta'])
            ->orderByDesc('v.cobrada_en')
            ->get(['v.id', 'v.codigo', 'v.cobrada_en', 'v.total', 'v.descuento', 'v.observaciones', 'c.nombre_razon_social']);
        $pagos = $db->table('ventas_clinicas_solicitudes')
            ->whereIn('venta_id', $ventas->pluck('id'))
            ->get(['venta_id', 'pagos', 'cambio'])
            ->groupBy('venta_id');

        $detalles = $db->table('carrito_venta_detalles')
            ->whereIn('carrito_venta_id', $ventas->pluck('id'))
            ->get(['id', 'carrito_venta_id', 'codigo_item', 'nombre_item', 'cantidad', 'total'])
            ->groupBy('carrito_venta_id');

        return response()->json(['data' => $ventas->map(fn (object $venta): array => [
            'id' => $venta->id,
            'codigo' => $venta->codigo,
            'cobrada_en' => Carbon::parse($venta->cobrada_en, config('app.timezone'))->toIso8601String(),
            'total' => $venta->total,
            'observaciones' => $venta->observaciones,
            'descuento' => $venta->descuento,
            'cobros' => self::cobros($pagos->get($venta->id, collect())->all(), $venta->total),
            'cliente' => ['nombre_razon_social' => $venta->nombre_razon_social],
            'detalles' => $detalles->get($venta->id, collect())->values(),
        ])->values()])->header('Cache-Control', 'no-store');
    }

    // Importes en centavos. Solo desglosar si los pagos coinciden con el total neto.
    public static function cobros(array $registros, string|float|int $total): ?array
    {
        if (count($registros) !== 1) {
            return null;
        }
        $registro = $registros[0];
        $pagos = json_decode($registro->pagos ?? '', true);
        if (!is_array($pagos) || !$pagos || !is_numeric($registro->cambio) || $registro->cambio < 0) {
            return null;
        }
        $montos = ['efectivo' => 0, 'qr' => 0, 'otros' => 0];
        foreach ($pagos as $pago) {
            if (empty($pago['metodo']) || !is_string($pago['metodo']) || !is_numeric($pago['monto'] ?? null) || $pago['monto'] < 0) {
                return null;
            }
            $medio = match (strtoupper(trim($pago['metodo']))) {
                'EFECTIVO' => 'efectivo',
                'QR' => 'qr',
                default => 'otros',
            };
            $montos[$medio] += (int) round((float) $pago['monto'] * 100);
        }
        $montos['efectivo'] -= (int) round((float) $registro->cambio * 100);

        return $montos['efectivo'] >= 0 && array_sum($montos) === (int) round((float) $total * 100)
            ? $montos : null;
    }
}
