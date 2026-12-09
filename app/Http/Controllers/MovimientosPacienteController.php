<?php

namespace App\Http\Controllers;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Flows\Emergencias\CobrosEmergencia;
use App\Flows\Pacientes\Models\Paciente;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MovimientosPacienteController extends Controller
{
    public function __invoke(Request $request, Paciente $paciente, AccesoCompartido $acceso, CobrosEmergencia $cobros): JsonResponse
    {
        $acceso->exigir($request->user()->id, 'PACIENTES_VER');
        $datos = $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $db = $acceso->conexion();
        $ventas = $db->table('carritos_venta as v')->join('clientes as c', 'c.id', '=', 'v.cliente_id')
            ->leftJoin('ventas_clinicas_solicitudes as s', 's.venta_id', '=', 'v.id')
            ->where('c.paciente_id', $paciente->id)->where('v.estado', 'COMPLETADA')
            ->get(['v.id', 'v.codigo', 'v.total', 'v.descuento', 'v.cobrada_en', 'v.created_at', 'v.observaciones', 's.pagos', 's.cambio']);
        $detalles = $db->table('carrito_venta_detalles')->whereIn('carrito_venta_id', $ventas->pluck('id'))->orderBy('id')->get(['id', 'carrito_venta_id', 'nombre_item', 'cantidad', 'total'])->groupBy('carrito_venta_id');
        $movimientos = [];
        $descuentos = 0;
        foreach ($ventas as $venta) {
            $fecha = Carbon::parse($venta->cobrada_en ?? $venta->created_at, config('app.timezone'))->toIso8601String();
            $categoria = str_contains(mb_strtolower($venta->observaciones ?? ''), 'farmacia') ? 'Farmacia' : 'Ventas y servicios';
            foreach ($detalles->get($venta->id, collect()) as $detalle) {
                $movimientos[] = ['id' => 'venta-'.$detalle->id, 'pacienteId' => $paciente->id, 'tipo' => 'consumo',
                    'concepto' => $detalle->nombre_item.' × '.(float) $detalle->cantidad, 'categoria' => $categoria,
                    'fecha' => $fecha, 'importe' => (float) $detalle->total, 'referencia' => $venta->codigo];
            }
            $descuentos += (int) round((float) $venta->descuento * 100);
            $pagos = $venta->pagos ? json_decode($venta->pagos, true, 512, JSON_THROW_ON_ERROR) : [];
            $importe = $pagos ? round(array_sum(array_column($pagos, 'monto')) - (float) $venta->cambio, 2) : (float) $venta->total;
            $movimientos[] = ['id' => 'pago-venta-'.$venta->id, 'pacienteId' => $paciente->id, 'tipo' => 'pago', 'concepto' => 'Pago '.$venta->codigo,
                'categoria' => $categoria, 'fecha' => $fecha, 'importe' => $importe, 'referencia' => $venta->codigo,
                'desglosePagos' => $this->desglose($pagos, $importe)];
        }
        $emergencias = DB::table('emergencias as e')->join('atenciones as a', 'a.id', '=', 'e.atencion_id')
            ->where('a.paciente_id', $paciente->id)->get(['e.id', 'e.codigo_emergencia', 'e.datos_ingreso', 'a.iniciada_en']);
        foreach ($emergencias as $emergencia) {
            $ingreso = json_decode($emergencia->datos_ingreso ?? '{}', true, 512, JSON_THROW_ON_ERROR) ?: [];
            foreach ($ingreso['consumos'] ?? [] as $indice => $consumo) {
                $movimientos[] = ['id' => 'emergencia-'.$emergencia->id.'-'.($consumo['registroId'] ?? $consumo['id'] ?? $indice).'-'.$indice, 'pacienteId' => $paciente->id, 'tipo' => 'consumo',
                    'concepto' => $consumo['nombre'] ?? $consumo['detalle'] ?? 'Consumo de Emergencias', 'categoria' => 'Emergencias',
                    'fecha' => Carbon::parse($consumo['creadoEn'] ?? $consumo['fecha'] ?? $consumo['inicio'] ?? $emergencia->iniciada_en, config('app.timezone'))->toIso8601String(),
                    'importe' => $cobros->importe($consumo), 'referencia' => $emergencia->codigo_emergencia];
            }
            foreach ($ingreso['pagos'] ?? [] as $pago) {
                $descuentos += (int) round((float) ($pago['descuento'] ?? 0) * 100);
                $movimientos[] = ['id' => 'pago-emergencia-'.$emergencia->id.'-'.$pago['id'], 'pacienteId' => $paciente->id, 'tipo' => 'pago',
                    'concepto' => 'Pago de Emergencias', 'categoria' => 'Emergencias', 'fecha' => Carbon::parse($pago['fecha'], config('app.timezone'))->toIso8601String(),
                    'importe' => (float) $pago['importe'], 'referencia' => $emergencia->codigo_emergencia,
                    'desglosePagos' => $this->desglose($pago['metodos'] ?? [], (float) $pago['importe'])];
            }
        }
        $coleccion = collect($movimientos)->sortBy([['fecha', 'desc'], ['id', 'asc']])->values();
        $consumido = $coleccion->where('tipo', 'consumo')->sum(fn (array $m): int => (int) round($m['importe'] * 100));
        $pagado = $coleccion->where('tipo', 'pago')->sum(fn (array $m): int => (int) round($m['importe'] * 100));
        $pagina = (int) ($datos['page'] ?? 1);

        return response()->json(['data' => $coleccion->slice(($pagina - 1) * 50, 50)->values(), 'total' => $coleccion->count(),
            'current_page' => $pagina, 'last_page' => max(1, (int) ceil($coleccion->count() / 50)),
            'resumen' => ['consumido' => $consumido / 100, 'pagado' => $pagado / 100, 'descuentos' => $descuentos / 100, 'saldo' => max(0, $consumido - $pagado - $descuentos) / 100],
        ])->header('Cache-Control', 'no-store');
    }

    /** @param list<array{metodo: string, monto: float|int|string}> $pagos @return list<array{metodo: string, importe: float}> */
    private function desglose(array $pagos, float $importe): array
    {
        $cambio = max(0, (int) round((array_sum(array_column($pagos, 'monto')) - $importe) * 100));

        return array_map(function (array $pago) use (&$cambio): array {
            $centavos = (int) round((float) $pago['monto'] * 100);
            if (mb_strtoupper($pago['metodo']) === 'EFECTIVO') {
                $descontar = min($centavos, $cambio);
                $centavos -= $descontar;
                $cambio -= $descontar;
            }

            return ['metodo' => $pago['metodo'], 'importe' => $centavos / 100];
        }, $pagos);
    }
}
