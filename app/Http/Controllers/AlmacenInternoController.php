<?php

namespace App\Http\Controllers;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Flows\Inventario\RegistroArticuloInterno;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AlmacenInternoController
{
    private function conexion(Request $request, AccesoCompartido $acceso): Connection
    {
        abort_unless($request->user(), 401);
        abort_unless($acceso->esAdministrador($request->user()->id), 403, 'No tienes permiso para administrar el almacén interno.');

        return $acceso->conexion();
    }

    public function opciones(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        $db = $this->conexion($request, $acceso);

        return response()->json([
            'unidades' => $db->table('unidades_inventario')->where('activo', true)->orderBy('nombre')->get(['id', 'nombre']),
            'almacenes' => RegistroArticuloInterno::almacenes($db, $acceso->almacenesPermitidos())->orderBy('s.nombre')->orderBy('a.nombre')
                ->get(['a.id', 'a.nombre', 'a.tipos_item', 's.nombre as sucursal']),
            'tipos' => RegistroArticuloInterno::TIPOS,
        ]);
    }

    public function index(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        $db = $this->conexion($request, $acceso);
        $d = $request->validate(['almacen' => 'required|integer|min:1']);
        $almacen = RegistroArticuloInterno::almacenes($db, $acceso->almacenesPermitidos())->where('a.id', $d['almacen'])->first(['a.id']);
        abort_unless($almacen, 403, 'El almacén no está activo o no está asignado a tu usuario.');
        $existencias = $db->table('existencias_lote as e')->join('lotes_items as l', 'l.id', '=', 'e.lote_id')
            ->where('e.almacen_id', $almacen->id)->groupBy('l.item_id')
            ->selectRaw('l.item_id, SUM(e.cantidad) as cantidad, MIN(CASE WHEN e.cantidad > 0 THEN l.vencimiento END) as vencimiento');
        $items = $db->table('items_inventario as i')->joinSub($existencias, 'e', 'e.item_id', '=', 'i.id')
            ->join('unidades_inventario as u', 'u.id', '=', 'i.unidad_id')
            ->join('productos_base as p', 'p.id', '=', 'i.producto_base_id')
            ->join('tipos_inventario as t', 't.id', '=', 'p.tipo_id')
            ->leftJoin('clinico_items_almacen_interno as m', 'm.item_id', '=', 'i.id')
            ->where('i.estado', 'ACTIVO')->where('p.estado', 'ACTIVO')->whereIn('t.tipo_base', ['PRODUCTO', 'INSUMO'])
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('medicamento_componentes as c')->whereColumn('c.item_id', 'i.id'))
            ->orderBy('i.nombre_comercial')->orderBy('i.id')
            ->get(['i.id', 'i.nombre_comercial as nombre', 'i.marca', 'i.codigo_barras as barras', 'i.descripcion', 'i.unidad_id', 'u.nombre as unidad', 'i.updated_at as version',
                't.tipo_base', 'm.tipo', 'm.controla_vencimiento', 'm.controla_lote', 'm.caracteristicas', 'e.cantidad', 'e.vencimiento'])
            ->map(function (object $i): array {
                $i->cantidad = (float) $i->cantidad;
                $i->controla_vencimiento = $i->tipo === null ? $i->vencimiento !== null : (bool) $i->controla_vencimiento;
                $i->controla_lote = (bool) $i->controla_lote;
                $i->caracteristicas = json_decode($i->caracteristicas ?? '{}', true, 512, JSON_THROW_ON_ERROR);

                return (array) $i;
            });

        return response()->json(['data' => $items])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, AccesoCompartido $acceso, RegistroArticuloInterno $registro): JsonResponse
    {
        $db = $this->conexion($request, $acceso);

        return response()->json($registro->registrar($db, $request, $acceso->almacenesPermitidos()), 201);
    }

    public function update(int $item, Request $request, AccesoCompartido $acceso, RegistroArticuloInterno $registro): JsonResponse
    {
        $db = $this->conexion($request, $acceso);
        $registro->editar($db, $item, $request, $acceso->almacenesPermitidos());

        return response()->json(['id' => $item]);
    }
}
