<?php

namespace App\Flows\Farmacia\Http;

use App\Flows\Autenticacion\AccesoCompartido;
use Illuminate\Database\Connection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class MedicamentosController
{
    private const CATALOGOS = ['presentaciones' => 'unidades_inventario', 'familias' => 'clasificaciones_inventario'];

    private function conexion(Request $request, AccesoCompartido $acceso): Connection
    {
        abort_unless($request->user() && ($acceso->esAdministrador($request->user()->id) || $acceso->soloAlmacenFarmacia($request->user()->id)), 403, 'El registro requiere administración del catálogo compartido.');

        return $acceso->conexion();
    }

    public function opciones(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        $db = $this->conexion($request, $acceso);
        $permitidos = $acceso->almacenesPermitidos();
        $opciones = [];
        foreach (self::CATALOGOS as $nombre => $tabla) {
            $opciones[$nombre] = $db->table($tabla)->where('activo', true)->orderBy('nombre')->get(['id', 'nombre']);
        }
        $opciones['almacenes'] = $db->table('almacenes_inventario as a')->join('sucursales_inventario as s', 's.id', '=', 'a.sucursal_id')
            ->where('a.activo', true)->where('s.activo', true)->whereJsonContains('a.tipos_item', 'Productos')
            ->when($permitidos !== null, fn ($query) => $query->whereIn('a.id', $permitidos))
            ->orderBy('s.nombre')->orderBy('a.nombre')->get(['a.id', 'a.nombre', 's.nombre as sucursal']);

        return response()->json($opciones);
    }

    public function catalogo(string $catalogo, Request $request, AccesoCompartido $acceso): JsonResponse
    {
        $db = $this->conexion($request, $acceso);
        $tabla = self::CATALOGOS[$catalogo] ?? abort(404);
        $nombre = Str::squish($request->validate(['nombre' => 'required|string|max:100'])['nombre']);
        $id = (string) Str::uuid();
        $insertado = $db->table($tabla)->insertOrIgnore(['id' => $id, 'nombre' => $nombre, 'clave' => Str::upper(Str::ascii($nombre)),
            'activo' => true, 'created_at' => now(), 'updated_at' => now()]);
        abort_unless($insertado, 422, 'Ese nombre ya existe en el catálogo.');

        return response()->json(compact('id', 'nombre'), 201);
    }

    public function store(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        $db = $this->conexion($request, $acceso);
        $activo = fn (string $tabla) => Rule::exists("usuarios.$tabla", 'id')->where('activo', true);
        $permitidos = $acceso->almacenesPermitidos();
        if ($permitidos !== null) {
            foreach ($request->input('lotes', [['almacen' => $request->input('almacen')]]) as $lote) {
                abort_unless(in_array((int) ($lote['almacen'] ?? 0), $permitidos, true), 403, 'Solo puedes registrar ítems en tu almacén asignado.');
            }
        }
        $d = $request->validate([
            'solicitud' => 'required|uuid', 'almacen' => 'required_without:lotes|integer',
            'nombre' => 'required|string|max:150', 'descripcion' => 'required|string|max:1000',
            'generico' => 'required|string|max:150', 'laboratorio' => 'required|string|max:100',
            'presentacion' => ['required', 'uuid', $activo('unidades_inventario')],
            'componentes' => 'required|array|list|min:1|max:20',
            'componentes.*' => 'required|array:familia,valor,unidad,componente',
            'componentes.*.familia' => ['required', 'uuid', $activo('clasificaciones_inventario')],
            'componentes.*.componente' => 'sometimes|required|string|max:150',
            'componentes.*.valor' => 'required|string|max:40',
            'componentes.*.unidad' => 'required|string|max:40',
            'cantidad' => 'required_without:lotes|integer|min:1|max:99999999', 'lote' => 'required_without:lotes|string|max:80',
            'vence' => 'required_without:lotes|date_format:Y-m-d', 'barras' => 'nullable|string|max:100',
            'venta1' => 'required_without:lotes|numeric|decimal:0,2|min:0|max:99999999', 'venta2' => 'nullable|numeric|decimal:0,2|min:0|max:99999999',
        ]);
        $reglasLote = [
            'almacen' => 'required|integer', 'cantidad' => 'required|integer|min:1|max:99999999',
            'lote' => 'required|string|max:80', 'vence' => 'required|date_format:Y-m-d',
            'venta1' => 'required|numeric|decimal:0,2|min:0|max:99999999',
            'venta2' => 'nullable|numeric|decimal:0,2|min:0|max:99999999',
        ];
        $reglasLotes = ['lotes' => 'sometimes|required|array|list|min:1|max:20', 'lotes.*' => 'required|array:almacen,cantidad,lote,vence,venta1,venta2'];
        foreach ($reglasLote as $campo => $regla) {
            $reglasLotes['lotes.*.'.$campo] = $regla;
        }
        $d = array_merge($d, $request->validate($reglasLotes));
        $lotes = $d['lotes'] ?? [array_intersect_key($d, $reglasLote)];
        $clavesLotes = array_map(fn (array $lote): string => Str::upper(Str::ascii(Str::squish($lote['lote']))), $lotes);
        abort_unless(count(array_unique($clavesLotes)) === count($clavesLotes), 422, 'Cada lote debe tener un número diferente.');
        try {
            $id = $db->transaction(function () use ($db, $request, $d, $lotes) {
                $usuario = $request->user()->id;
                $db->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [$d['solicitud']]);
                $huella = hash('sha256', json_encode($d, JSON_THROW_ON_ERROR));
                $anterior = $db->table('ingresos_stock')->where('solicitud_id', $d['solicitud'])->first();
                if ($anterior) {
                    abort_unless($anterior->usuario_id === $usuario && $anterior->huella === $huella, 409, 'La solicitud ya fue utilizada.');

                    return $anterior->id;
                }
                $tipo = $db->table('tipos_inventario')->where('tipo_base', 'PRODUCTO')->where('activo', true)->orderBy('nombre')->value('id');
                abort_unless($tipo, 422, 'Falta configurar un tipo de inventario Producto.');
                $fechas = ['created_at' => now(), 'updated_at' => now()];
                $clave = Str::upper(Str::ascii(Str::squish($d['generico'])));
                $db->table('productos_base')->insertOrIgnore(['clave' => $clave, 'nombre' => Str::squish($d['generico']), 'tipo_id' => $tipo,
                    'clasificacion_id' => $d['componentes'][0]['familia'], 'estado' => 'ACTIVO', ...$fechas]);
                $base = $db->table('productos_base as g')->join('tipos_inventario as t', 't.id', '=', 'g.tipo_id')->where('g.clave', $clave)
                    ->where('g.estado', 'ACTIVO')->where('t.activo', true)->where('t.tipo_base', 'PRODUCTO')->value('g.id');
                abort_unless($base, 422, 'El genérico existe con otro tipo o está inactivo.');
                $presentacion = $db->table('unidades_inventario')->where('id', $d['presentacion'])->where('activo', true)->value('nombre');
                abort_unless($presentacion, 422, 'Presentación inactiva.');
                $potencias = array_map(fn ($c) => $c['valor'].' '.$c['unidad'], $d['componentes']);
                $etiqueta = $presentacion.' '.implode(' + ', $potencias);
                abort_if(mb_strlen($etiqueta) > 150, 422, 'La descripción combinada de presentación y concentración supera 150 caracteres.');
                $claveItem = hash('sha256', json_encode(array_map(fn ($s) => Str::upper(Str::ascii(Str::squish($s))), [$d['nombre'], $d['laboratorio'], $etiqueta])));
                $precios = ['precio_1' => $lotes[0]['venta1'] ?? 0, 'precio_2' => $lotes[0]['venta2'] ?? 0, 'precio_3' => 0];
                $item = $db->table('items_inventario')->insertGetId(['producto_base_id' => $base, 'nombre_comercial' => $d['nombre'], 'descripcion' => $d['descripcion'],
                    'marca' => $d['laboratorio'], 'presentacion' => $etiqueta, 'unidad_id' => $d['presentacion'], 'clave' => $claveItem,
                    'codigo_barras' => $d['barras'] ?? null, 'estado' => 'ACTIVO', ...$precios, ...$fechas]);
                foreach ($d['componentes'] as $i => $c) {
                    $db->table('medicamento_componentes')->insert(['item_id' => $item, 'posicion' => $i + 1, 'familia_id' => $c['familia'],
                        'componente' => $c['componente'] ?? null, 'concentracion' => $c['valor'], 'unidad_concentracion' => $c['unidad']]);
                }
                $primerIngreso = null;
                foreach ($lotes as $indice => $registro) {
                    $almacen = $db->table('almacenes_inventario as a')->join('sucursales_inventario as s', 's.id', '=', 'a.sucursal_id')
                        ->where('a.id', $registro['almacen'])->where('a.activo', true)->where('s.activo', true)->whereJsonContains('a.tipos_item', 'Productos')
                        ->lockForUpdate()->first(['a.nombre', 's.nombre as sucursal']);
                    abort_unless($almacen, 422, 'Selecciona un almacén activo que admita productos.');
                    $precios = ['precio_1' => $registro['venta1'], 'precio_2' => $registro['venta2'] ?? 0, 'precio_3' => 0];
                    $lote = $db->table('lotes_items')->insertGetId(['item_id' => $item, 'numero' => $registro['lote'], 'clave' => Str::upper(Str::ascii(Str::squish($registro['lote']))),
                        'vencimiento' => $registro['vence'], ...$precios, ...$fechas]);
                    $db->table('existencias_lote')->insert(['lote_id' => $lote, 'almacen_id' => $registro['almacen'], 'cantidad' => $registro['cantidad'],
                        'fecha_ingreso' => today(), 'costo_unitario' => 0, ...$fechas]);
                    $ingreso = $db->table('ingresos_stock')->insertGetId(['solicitud_id' => $indice === 0 ? $d['solicitud'] : (string) Str::uuid(), 'huella' => $huella, 'fecha' => today(),
                        'proveedor' => 'Saldo inicial de farmacia', 'almacen_id' => $registro['almacen'], 'almacen_nombre' => $almacen->sucursal.' - '.$almacen->nombre,
                        'usuario_id' => $usuario, 'total' => 0, ...$fechas]);
                    $db->table('detalles_ingreso_stock')->insert(['ingreso_id' => $ingreso, 'lote_id' => $lote, 'cantidad' => $registro['cantidad'],
                        'subtotal' => 0, 'costo_unitario' => 0, 'datos' => json_encode(['itemId' => $item, 'codigo' => 'ITM-'.str_pad($item, 6, '0', STR_PAD_LEFT),
                            'producto' => $d['nombre'], 'generico' => $d['generico'], 'categoria' => 'Sin categoría', 'marca' => $d['laboratorio'], 'lote' => $registro['lote'],
                            'unidad' => $presentacion, 'vence' => $registro['vence'], 'observacion' => 'Alta de medicamento', 'precio1' => $precios['precio_1'],
                            'precio2' => $precios['precio_2'], 'precio3' => 0], JSON_THROW_ON_ERROR), ...$fechas]);
                    $primerIngreso ??= $ingreso;
                }

                return $primerIngreso;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(422, 'Ya existe esa presentación del medicamento o su código de barras.');
        }

        return response()->json(['ingreso_id' => $id], 201);
    }
}
