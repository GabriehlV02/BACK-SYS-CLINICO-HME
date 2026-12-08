<?php

namespace App\Http\Controllers;

use App\Flows\Autenticacion\AccesoCompartido;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class DevolucionesFarmaciaController
{
    public function __construct(private AccesoCompartido $acceso) {}

    private function autorizar(Request $request): void
    {
        $this->acceso->exigir($request->user()->id, 'FARMACIA_GESTIONAR');
    }

    private function almacenes(): Builder
    {
        $permitidos = $this->acceso->almacenesPermitidos();

        return $this->acceso->conexion()->table('almacenes_inventario as a')
            ->join('sucursales_inventario as s', 's.id', '=', 'a.sucursal_id')
            ->where('a.activo', true)->where('s.activo', true)
            ->when($permitidos !== null, fn ($q) => $q->whereIn('a.id', $permitidos));
    }

    public function opciones(Request $request): JsonResponse
    {
        $this->autorizar($request);

        return response()->json(['data' => $this->almacenes()->orderBy('s.nombre')->orderBy('a.nombre')
            ->get(['a.id', 'a.nombre', 's.nombre as sucursal'])])->header('Cache-Control', 'no-store');
    }

    public function productos(Request $request): JsonResponse
    {
        $this->autorizar($request);
        $datos = $request->validate(['almacen_id' => ['required', 'integer', 'min:1'], 'buscar' => ['nullable', 'string', 'max:120'], 'page' => ['sometimes', 'integer', 'min:1']]);
        abort_unless($this->almacenes()->where('a.id', $datos['almacen_id'])->exists(), 403, 'No tienes acceso al almacén seleccionado.');
        $termino = trim($datos['buscar'] ?? '');
        $codigo = ctype_digit($termino) ? (int) $termino : (preg_match('/^ITM-0*(\d+)$/i', $termino, $coincidencia) ? (int) $coincidencia[1] : 0);
        $filas = $this->acceso->conexion()->table('existencias_lote as e')->join('lotes_items as l', 'l.id', '=', 'e.lote_id')
            ->join('items_inventario as i', 'i.id', '=', 'l.item_id')->join('productos_base as p', 'p.id', '=', 'i.producto_base_id')
            ->join('tipos_inventario as t', 't.id', '=', 'p.tipo_id')->join('unidades_inventario as u', 'u.id', '=', 'i.unidad_id')
            ->where('e.almacen_id', $datos['almacen_id'])->where('e.cantidad', '>', 0)->whereIn('t.tipo_base', ['PRODUCTO', 'INSUMO'])
            ->when($termino !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('i.nombre_comercial', '%'.$termino.'%')->orWhereLike('l.numero', '%'.$termino.'%')->orWhere('i.id', $codigo)))
            ->orderBy('i.nombre_comercial')->orderBy('l.vencimiento')->orderBy('l.id')
            ->paginate(20, ['l.id as lote_id', 'i.id as item_id', 'i.nombre_comercial as nombre', 'l.numero as lote', 'l.vencimiento', 'u.nombre as unidad', 'e.cantidad as disponible']);

        return response()->json($filas)->header('Cache-Control', 'no-store');
    }

    public function index(Request $request): JsonResponse
    {
        $this->autorizar($request);
        $datos = $request->validate(['buscar' => ['nullable', 'string', 'max:120'], 'page' => ['sometimes', 'integer', 'min:1']]);
        $permitidos = $this->acceso->almacenesPermitidos();
        $termino = trim($datos['buscar'] ?? '');
        $registros = $this->acceso->conexion()->table('farmacia_devoluciones')
            ->when($permitidos !== null, fn ($q) => $q->where(fn ($q) => $q->whereIn('almacen_origen_id', $permitidos)->orWhereIn('almacen_destino_id', $permitidos)))
            ->when($termino !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('origen', '%'.$termino.'%')->orWhereLike('destino', '%'.$termino.'%')->orWhereLike('responsable', '%'.$termino.'%')->orWhereLike('motivo', '%'.$termino.'%')))
            ->orderByDesc('created_at')->orderBy('id')->paginate(20, ['id', 'origen', 'destino', 'responsable', 'motivo', 'movimientos', 'created_at']);
        $registros->through(fn (object $registro): array => $this->presentar($registro));

        return response()->json($registros)->header('Cache-Control', 'no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $this->autorizar($request);
        $datos = $request->validate([
            'solicitud_id' => ['required', 'uuid'], 'almacen_origen_id' => ['required', 'integer', 'min:1'],
            'almacen_destino_id' => ['required', 'integer', 'min:1', 'different:almacen_origen_id'],
            'motivo' => ['required', 'string', 'max:1000'], 'detalles' => ['required', 'array', 'min:1', 'max:100'],
            'detalles.*' => ['required', 'array:lote_id,cantidad'], 'detalles.*.lote_id' => ['required', 'integer', 'min:1', 'distinct'],
            'detalles.*.cantidad' => ['required', 'numeric', 'decimal:0,3', 'min:0.001', 'max:999999999'],
        ]);
        $datos['motivo'] = mb_strtoupper(trim($datos['motivo']));
        abort_if($datos['motivo'] === '', 422, 'Indica el motivo de la devolución.');
        $lineas = collect($datos['detalles'])->map(fn (array $d): array => ['lote_id' => (int) $d['lote_id'], 'cantidad' => (int) round((float) $d['cantidad'] * 1000)])->sortBy('lote_id')->values();
        $huella = hash('sha256', json_encode([(int) $datos['almacen_origen_id'], (int) $datos['almacen_destino_id'], $datos['motivo'], $lineas->all()], JSON_THROW_ON_ERROR));
        $db = $this->acceso->conexion();
        $registro = $db->transaction(function () use ($db, $datos, $lineas, $huella, $request): object {
            $almacenes = $this->almacenes()->whereIn('a.id', [$datos['almacen_origen_id'], $datos['almacen_destino_id']])->orderBy('a.id')->lockForUpdate()
                ->get(['a.id', 'a.nombre', 'a.tipos_item', 's.nombre as sucursal'])->keyBy('id');
            abort_unless($almacenes->count() === 2, 403, 'Selecciona dos almacenes activos a los que tengas acceso.');
            $anterior = $db->table('farmacia_devoluciones')->where('id', $datos['solicitud_id'])->first();
            if ($anterior) {
                abort_unless($anterior->usuario_id === $request->user()->id && hash_equals($anterior->huella, $huella), 409, 'La solicitud ya fue utilizada con otros datos.');

                return $anterior;
            }
            $origen = $almacenes->get($datos['almacen_origen_id']);
            $destino = $almacenes->get($datos['almacen_destino_id']);
            $movimientos = $this->mover($lineas, $origen, $destino);
            $db->table('farmacia_devoluciones')->insert([
                'id' => $datos['solicitud_id'], 'huella' => $huella, 'almacen_origen_id' => $origen->id, 'almacen_destino_id' => $destino->id,
                'origen' => $origen->sucursal.' · '.$origen->nombre, 'destino' => $destino->sucursal.' · '.$destino->nombre,
                'usuario_id' => $request->user()->id, 'responsable' => trim($request->user()->nombres.' '.($request->user()->apellidos ?? '')),
                'motivo' => $datos['motivo'], 'movimientos' => json_encode($movimientos, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $db->table('farmacia_devoluciones')->where('id', $datos['solicitud_id'])->first();
        }, 3);

        return response()->json(['data' => $this->presentar($registro)], 201);
    }

    /** @param Collection<int, array{lote_id: int, cantidad: int}> $lineas @return list<array<string, mixed>> */
    private function mover(Collection $lineas, object $origen, object $destino): array
    {
        $db = $this->acceso->conexion();
        $tipos = json_decode($destino->tipos_item ?? '[]', true, 512, JSON_THROW_ON_ERROR);
        $movimientos = [];
        foreach ($lineas as $linea) {
            $lote = $db->table('lotes_items as l')->join('items_inventario as i', 'i.id', '=', 'l.item_id')
                ->join('productos_base as p', 'p.id', '=', 'i.producto_base_id')->join('tipos_inventario as t', 't.id', '=', 'p.tipo_id')
                ->join('unidades_inventario as u', 'u.id', '=', 'i.unidad_id')->where('l.id', $linea['lote_id'])
                ->first(['l.id', 'l.numero', 'l.vencimiento', 'i.id as item_id', 'i.nombre_comercial', 't.tipo_base', 'u.nombre as unidad']);
            abort_unless($lote && in_array($lote->tipo_base, ['PRODUCTO', 'INSUMO'], true), 422, 'Selecciona medicamentos o insumos existentes.');
            abort_unless(in_array($lote->tipo_base === 'PRODUCTO' ? 'Productos' : 'Insumos', $tipos, true), 422, 'El almacén de destino no admite el tipo de '.$lote->nombre_comercial.'.');
            $existencia = $db->table('existencias_lote')->where('lote_id', $lote->id)->where('almacen_id', $origen->id)->lockForUpdate()->first();
            abort_unless($existencia && (int) round((float) $existencia->cantidad * 1000) >= $linea['cantidad'], 422, 'Stock insuficiente en el origen para '.$lote->nombre_comercial.'. Actualiza las existencias.');
            $cantidad = $linea['cantidad'] / 1000;
            $db->table('existencias_lote')->where('id', $existencia->id)->decrement('cantidad', $cantidad, ['updated_at' => now()]);
            $receptor = $db->table('existencias_lote')->where('lote_id', $lote->id)->where('almacen_id', $destino->id)->lockForUpdate()->first();
            if ($receptor) {
                $costo = $receptor->costo_unitario;
                if ($existencia->costo_unitario !== null && $costo !== null) {
                    $costo = round(((float) $receptor->cantidad * (float) $costo + $cantidad * (float) $existencia->costo_unitario) / ((float) $receptor->cantidad + $cantidad), 4);
                }
                $db->table('existencias_lote')->where('id', $receptor->id)->increment('cantidad', $cantidad, ['costo_unitario' => $costo ?? $existencia->costo_unitario, 'updated_at' => now()]);
            } else {
                $db->table('existencias_lote')->insert(['lote_id' => $lote->id, 'almacen_id' => $destino->id, 'cantidad' => $cantidad, 'costo_unitario' => $existencia->costo_unitario, 'fecha_ingreso' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
            }
            $movimientos[] = ['lote_id' => $lote->id, 'item_id' => $lote->item_id, 'producto' => $lote->nombre_comercial, 'lote' => $lote->numero, 'vencimiento' => $lote->vencimiento, 'unidad' => $lote->unidad, 'cantidad' => $cantidad];
        }

        return $movimientos;
    }

    /** @return array<string, mixed> */
    private function presentar(object $registro): array
    {
        return ['id' => $registro->id, 'origen' => $registro->origen, 'destino' => $registro->destino, 'responsable' => $registro->responsable,
            'motivo' => $registro->motivo, 'fecha' => Carbon::parse($registro->created_at, config('app.timezone'))->toIso8601String(), 'movimientos' => json_decode($registro->movimientos, true, 512, JSON_THROW_ON_ERROR)];
    }
}
