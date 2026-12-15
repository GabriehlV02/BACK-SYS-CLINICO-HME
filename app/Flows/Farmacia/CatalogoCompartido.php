<?php

namespace App\Flows\Farmacia;

use App\Flows\Autenticacion\AccesoCompartido;
use Illuminate\Support\Facades\DB;

class CatalogoCompartido
{
    public function obtener(?int $almacenId = null, bool $soloVendibles = false): array
    {
        $db = DB::connection('usuarios');
        $almacenes = app(AccesoCompartido::class)->almacenesPermitidos();
        if ($almacenId !== null) {
            abort_unless($almacenes === null || in_array($almacenId, $almacenes, true), 403, 'No tienes acceso al almacén seleccionado.');
            abort_unless($db->table('almacenes_inventario as a')->join('sucursales_inventario as s', 's.id', '=', 'a.sucursal_id')->where('a.id', $almacenId)->where('a.activo', true)->where('s.activo', true)->exists(), 422, 'El almacén seleccionado no está activo.');
            $almacenes = [$almacenId];
        }
        $existencias = $db->table('existencias_lote as e')->join('lotes_items as l', 'l.id', '=', 'e.lote_id')
            ->when($almacenes !== null, fn ($q) => $q->whereIn('e.almacen_id', $almacenes))
            ->selectRaw($soloVendibles
                ? 'l.item_id, SUM(CASE WHEN e.cantidad > 0 AND (l.vencimiento IS NULL OR l.vencimiento >= ?) THEN e.cantidad ELSE 0 END) as cantidad'
                : 'l.item_id, SUM(e.cantidad) as cantidad', $soloVendibles ? [now()->toDateString()] : [])->groupBy('l.item_id')->pluck('cantidad', 'item_id');
        $vencimientos = $db->table('existencias_lote as e')->join('lotes_items as l', 'l.id', '=', 'e.lote_id')
            ->when($soloVendibles, fn ($q) => $q->whereDate('l.vencimiento', '>=', now()->toDateString()))
            ->where('e.cantidad', '>', 0)->whereNotNull('l.vencimiento')
            ->when($almacenes !== null, fn ($q) => $q->whereIn('e.almacen_id', $almacenes))
            ->selectRaw('l.item_id, MIN(l.vencimiento) as fecha_vencimiento')->groupBy('l.item_id')->pluck('fecha_vencimiento', 'item_id');
        $fechasFisicas = $soloVendibles ? $db->table('existencias_lote as e')->join('lotes_items as l', 'l.id', '=', 'e.lote_id')
            ->where('e.cantidad', '>', 0)->whereNotNull('l.vencimiento')
            ->when($almacenes !== null, fn ($q) => $q->whereIn('e.almacen_id', $almacenes))
            ->selectRaw('l.item_id, MIN(l.vencimiento) as fecha_vencimiento')->groupBy('l.item_id')->pluck('fecha_vencimiento', 'item_id') : $vencimientos;
        $lotes = $db->table('existencias_lote as e')->join('lotes_items as l', 'l.id', '=', 'e.lote_id')
            ->where('e.cantidad', '>', 0)
            ->when($almacenes !== null, fn ($q) => $q->whereIn('e.almacen_id', $almacenes))
            ->selectRaw('l.id, l.item_id, l.numero, l.vencimiento, e.almacen_id, SUM(e.cantidad) as cantidad')
            ->groupBy('l.id', 'l.item_id', 'l.numero', 'l.vencimiento', 'e.almacen_id')
            ->orderByRaw('CASE WHEN l.vencimiento IS NULL THEN 1 ELSE 0 END')->orderBy('l.vencimiento')->orderBy('l.id')
            ->get()
            ->groupBy('item_id');
        $productos = $db->table('items_inventario as i')->join('productos_base as g', 'g.id', '=', 'i.producto_base_id')
            ->join('tipos_inventario as t', 't.id', '=', 'g.tipo_id')->join('unidades_inventario as u', 'u.id', '=', 'i.unidad_id')
            ->leftJoin('categorias_inventario as c', 'c.id', '=', 'g.categoria_id')
            ->where('i.estado', 'ACTIVO')->where('g.estado', 'ACTIVO')->where('t.activo', true)->where('u.activo', true)
            ->whereIn('t.tipo_base', ['PRODUCTO', 'INSUMO'])->orderBy('i.nombre_comercial')->orderBy('i.id')
            ->when($almacenes !== null, fn ($q) => $q->whereIn('i.id', $existencias->keys()))
            ->get(['i.id', 'i.codigo_barras', 'i.nombre_comercial', 'i.marca', 'i.presentacion', 'i.precio_1', 'i.precio_2', 'i.precio_3', 'g.nombre as generico', 't.tipo_base', 'u.nombre as unidad', 'c.nombre as categoria'])
            ->map(fn (object $i): array => ['id' => 'item-'.$i->id, 'contableId' => $i->id, 'origen' => 'CONTABLE', 'codigo' => 'ITM-'.str_pad((string) $i->id, 6, '0', STR_PAD_LEFT),
                'nombre' => $i->nombre_comercial, 'generico' => $i->generico, 'marca' => $i->marca, 'presentacion' => $i->presentacion,
                'tipo' => strtolower($i->tipo_base), 'unidad' => $i->unidad, 'categoria' => $i->categoria ?? 'Sin categoría',
                'precio' => (float) $i->precio_1, 'precio1' => $i->precio_1, 'precio2' => $i->precio_2, 'precio3' => $i->precio_3,
                'stock' => (float) ($existencias[$i->id] ?? 0), 'fechaVencimiento' => $vencimientos[$i->id] ?? $fechasFisicas[$i->id] ?? null,
                'lotes' => $lotes->get($i->id, collect())->map(fn (object $lote): array => [
                    'id' => (int) $lote->id, 'numero' => $lote->numero, 'fechaVencimiento' => $lote->vencimiento,
                    'almacenId' => (int) $lote->almacen_id, 'stock' => (float) $lote->cantidad,
                    'vendible' => $lote->vencimiento === null || $lote->vencimiento >= now()->toDateString(),
                ])->values()->all(),
            ])->all();
        $servicios = $db->table('servicios as s')->join('tipos_inventario as t', 't.id', '=', 's.tipo_id')
            ->leftJoin('unidades_inventario as u', 'u.id', '=', 's.unidad_id')->leftJoin('categorias_inventario as c', 'c.id', '=', 's.categoria_id')
            ->where('s.estado', 'ACTIVO')->where('t.activo', true)->where(fn ($q) => $q->whereNull('s.unidad_id')->orWhere('u.activo', true))->orderBy('s.nombre')->orderBy('s.id')
            ->get(['s.id', 's.nombre', 's.precio_venta', 's.modalidad_cobro', 't.nombre as tipo_servicio', 'u.nombre as unidad', 'c.nombre as categoria'])
            ->map(fn (object $s): array => ['id' => 'servicio-'.$s->id, 'contableId' => $s->id, 'origen' => 'CONTABLE', 'codigo' => 'SRV-'.str_pad((string) $s->id, 6, '0', STR_PAD_LEFT),
                'nombre' => $s->nombre, 'tipo' => 'servicio', 'tipoServicio' => $s->tipo_servicio, 'modalidadCobro' => $s->modalidad_cobro, 'unidad' => $s->unidad, 'categoria' => $s->categoria ?? 'Sin categoría', 'precio' => (float) $s->precio_venta])->all();

        return [...$productos, ...$servicios];
    }
}
