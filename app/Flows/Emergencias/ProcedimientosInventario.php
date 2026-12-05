<?php

namespace App\Flows\Emergencias;

use App\Flows\Autenticacion\AccesoCompartido;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProcedimientosInventario
{
    public function __construct(private AccesoCompartido $acceso) {}

    private function catalogo(): Builder
    {
        return $this->acceso->conexion()->table('servicios as s')->join('tipos_inventario as t', 't.id', '=', 's.tipo_id')
            ->where('t.clave', 'PROCEDIMIENTOS')->where('t.tipo_base', 'SERVICIO')->where('t.activo', true)->where('s.estado', 'ACTIVO');
    }

    public function buscar(string $busqueda): array
    {
        if (mb_strlen(trim($busqueda)) < 2) {
            return [];
        }
        $consulta = $this->catalogo()->where(function (Builder $query) use ($busqueda): void {
            $query->whereLike('s.nombre', '%'.$busqueda.'%');
            if (preg_match('/^SRV-0*([1-9][0-9]{0,14})$/i', $busqueda, $codigo)) {
                $query->orWhere('s.id', $codigo[1]);
            }
        })->orderBy('s.nombre')->orderBy('s.id')->limit(5)->get(['s.id', 's.nombre', 's.descripcion', 's.precio_venta', 's.precio_servicio']);
        $componentes = $this->acceso->conexion()->table('procedimiento_insumos as p')->join('items_inventario as i', 'i.id', '=', 'p.item_id')
            ->whereIn('p.servicio_id', $consulta->pluck('id'))->orderBy('i.nombre_comercial')->get(['p.*', 'i.nombre_comercial as nombre'])->groupBy('servicio_id');

        return $consulta->map(fn (object $servicio): array => [
            'id' => (int) $servicio->id, 'codigo' => 'SRV-'.str_pad((string) $servicio->id, 6, '0', STR_PAD_LEFT),
            'nombre' => $servicio->nombre, 'descripcion' => $servicio->descripcion, 'precio' => (float) $servicio->precio_venta,
            'precioServicio' => (float) ($servicio->precio_servicio ?? $servicio->precio_venta),
            'version' => $this->version($servicio, $componentes[$servicio->id] ?? collect()),
            'insumos' => ($componentes[$servicio->id] ?? collect())->map(fn (object $fila): array => ['itemId' => (int) $fila->item_id, 'nombre' => $fila->nombre, 'cantidad' => (float) $fila->cantidad, 'precioUnitario' => (float) $fila->precio_unitario])->values()->all(),
        ])->all();
    }

    private function version(object $servicio, Collection $componentes): string
    {
        return hash('sha256', json_encode([(int) $servicio->id, (string) $servicio->precio_venta, (string) $servicio->precio_servicio,
            $componentes->sortBy('item_id')->map(fn (object $fila): array => [(int) $fila->item_id, (string) $fila->cantidad, (string) $fila->precio_unitario])->values()->all()], JSON_THROW_ON_ERROR));
    }

    /** @param array{procedimientoId: int, almacenId: int, solicitudId: string, version: string} $datos */
    public function registrar(Request $request, string $emergencia, array $datos): object
    {
        $db = $this->acceso->conexion();
        $permitidos = $this->acceso->almacenesPermitidos();
        abort_if($permitidos !== null && ! in_array($datos['almacenId'], array_map('intval', $permitidos), true), 403, 'No tienes acceso al almacén seleccionado.');
        $huella = hash('sha256', json_encode(['procedimiento', $emergencia, $request->user()->id, $datos], JSON_THROW_ON_ERROR));

        return $db->transaction(function () use ($db, $request, $emergencia, $datos, $huella): object {
            $almacen = $db->table('almacenes_inventario as a')->join('sucursales_inventario as s', 's.id', '=', 'a.sucursal_id')
                ->where('a.id', $datos['almacenId'])->where('a.activo', true)->where('s.activo', true)->lockForUpdate()->first(['a.id']);
            abort_unless($almacen, 422, 'El almacén no está activo.');
            $existente = $db->table('clinico_consumos_inventario')->where('id', $datos['solicitudId'])->first();
            if ($existente) {
                abort_unless(hash_equals($existente->huella, $huella), 409, 'La solicitud ya fue utilizada con otros datos.');

                return $existente;
            }
            $servicio = $this->catalogo()->where('s.id', $datos['procedimientoId'])->lockForUpdate()->first(['s.*']);
            abort_unless($servicio, 422, 'El procedimiento ya no está activo.');
            $componentes = $db->table('procedimiento_insumos')->where('servicio_id', $servicio->id)->orderBy('item_id')->lockForUpdate()->get();
            abort_unless(hash_equals($this->version($servicio, $componentes), $datos['version']), 409, 'El precio o los insumos del procedimiento cambiaron. Vuelve a buscarlo antes de cargarlo.');
            abort_if($componentes->isEmpty(), 422, 'Configura los insumos del procedimiento antes de cargarlo a la cuenta.');
            $items = $db->table('items_inventario as i')->join('productos_base as p', 'p.id', '=', 'i.producto_base_id')->join('tipos_inventario as t', 't.id', '=', 'p.tipo_id')
                ->whereIn('i.id', $componentes->pluck('item_id'))->where('i.estado', 'ACTIVO')->where('p.estado', 'ACTIVO')->where('t.activo', true)->whereIn('t.tipo_base', ['INSUMO', 'PRODUCTO'])
                ->orderBy('i.id')->lockForUpdate()->get(['i.id', 'i.nombre_comercial'])->keyBy('id');
            abort_unless($items->count() === $componentes->count(), 422, 'Uno de los insumos del paquete ya no está activo.');
            $detalle = [];
            foreach ($componentes as $componente) {
                $detalle[] = ['itemId' => (int) $componente->item_id, 'nombre' => $items[$componente->item_id]->nombre_comercial, 'cantidad' => (float) $componente->cantidad, 'precioUnitario' => (float) $componente->precio_unitario];
            }
            $fecha = now()->toIso8601String();
            $observacion = 'Paquete: '.collect($detalle)->map(fn (array $fila): string => $fila['cantidad'].' × '.$fila['nombre'])->implode('; ');
            $consumo = ['id' => 'servicio-'.$servicio->id, 'itemId' => 'servicio-'.$servicio->id, 'registroId' => $datos['solicitudId'],
                'codigo' => 'SRV-'.str_pad((string) $servicio->id, 6, '0', STR_PAD_LEFT), 'nombre' => $servicio->nombre,
                'tipo' => 'servicio', 'tipoServicio' => 'PROCEDIMIENTOS', 'unidad' => 'Procedimiento', 'precio' => (float) $servicio->precio_venta,
                'cantidad' => 1, 'porHora' => false, 'inicio' => $fecha, 'fin' => null, 'almacenId' => $datos['almacenId'],
                'procedimiento' => ['precioServicio' => (float) ($servicio->precio_servicio ?? $servicio->precio_venta), 'insumos' => $detalle]];
            $registro = ['id' => $datos['solicitudId'], 'tipo' => 'procedimiento', 'detalle' => $servicio->nombre, 'cantidad' => 1, 'unidad' => 'procedimiento', 'fecha' => $fecha,
                'usuario' => trim(($request->user()->nombres ?? '').' '.($request->user()->apellidos ?? '')) ?: 'Enfermería', 'observacion' => $observacion];
            foreach ($componentes as $indice => $componente) {
                $restante = (int) round((float) $componente->cantidad * 1000);
                abort_if($restante <= 0, 422, 'La cantidad de un insumo del paquete no es válida.');
                $lotes = $db->table('existencias_lote as e')->join('lotes_items as l', 'l.id', '=', 'e.lote_id')
                    ->where('e.almacen_id', $datos['almacenId'])->where('l.item_id', $componente->item_id)->where('e.cantidad', '>', 0)
                    ->where(fn (Builder $query) => $query->whereNull('l.vencimiento')->orWhere('l.vencimiento', '>=', now()->toDateString()))
                    ->orderByRaw('CASE WHEN l.vencimiento IS NULL THEN 1 ELSE 0 END')->orderBy('l.vencimiento')->orderBy('e.id')->lockForUpdate()->get(['e.id', 'e.lote_id', 'e.cantidad']);
                $movimientos = [];
                foreach ($lotes as $lote) {
                    $cantidad = min($restante, (int) round((float) $lote->cantidad * 1000));
                    if ($cantidad <= 0) {
                        continue;
                    }
                    $db->table('existencias_lote')->where('id', $lote->id)->decrement('cantidad', $cantidad / 1000, ['updated_at' => now()]);
                    $movimientos[] = ['lote_id' => $lote->lote_id, 'cantidad' => $cantidad / 1000];
                    $restante -= $cantidad;
                    if ($restante === 0) {
                        break;
                    }
                }
                if ($restante > 0) {
                    throw ValidationException::withMessages(['stock' => 'Stock vigente insuficiente de '.$items[$componente->item_id]->nombre_comercial.'. No se descontó ningún insumo ni se cargó el procedimiento.']);
                }
                $db->table('clinico_consumos_inventario')->insert(['id' => $indice === 0 ? $datos['solicitudId'] : (string) Str::uuid(), 'emergencia_id' => $emergencia,
                    'usuario_id' => $request->user()->id, 'almacen_id' => $datos['almacenId'], 'item_id' => $componente->item_id, 'cantidad' => $componente->cantidad,
                    'huella' => $huella, 'datos_clinicos' => json_encode(['registro' => $registro, 'consumo' => $consumo], JSON_THROW_ON_ERROR),
                    'lotes' => json_encode($movimientos, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
            }

            return $db->table('clinico_consumos_inventario')->where('id', $datos['solicitudId'])->first();
        }, 3);
    }
}
