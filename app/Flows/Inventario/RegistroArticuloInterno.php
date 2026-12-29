<?php

namespace App\Flows\Inventario;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class RegistroArticuloInterno
{
    public const TIPOS = [
        'objeto' => ['material', 'color', 'dimensiones'],
        'equipo' => ['modelo', 'serie', 'potencia', 'voltaje', 'material', 'dimensiones'],
        'insumo' => ['material', 'medida', 'presentacion'],
        'higiene' => ['contenido', 'presentacion'],
        'limpieza' => ['contenido', 'presentacion', 'material'],
        'otro' => ['modelo', 'material', 'color', 'dimensiones', 'contenido', 'presentacion'],
    ];

    public static function almacenes(Connection $db, ?array $permitidos): Builder
    {
        return $db->table('almacenes_inventario as a')->join('sucursales_inventario as s', 's.id', '=', 'a.sucursal_id')
            ->where('a.activo', true)->where('s.activo', true)
            ->when($permitidos !== null, fn (Builder $q) => $q->whereIn('a.id', $permitidos));
    }

    private function validar(Request $request, bool $edicion): array
    {
        $tipo = $request->input('tipo');
        $consumible = in_array($tipo, ['insumo', 'higiene', 'limpieza', 'otro'], true);
        $reglas = [
            'tipo' => ['required', Rule::in(array_keys(self::TIPOS))],
            'nombre' => 'required|string|max:150', 'marca' => 'nullable|string|max:100',
            'barras' => 'nullable|string|max:100', 'descripcion' => 'nullable|string|max:1000',
            'unidad_id' => ['required', 'uuid', Rule::exists('usuarios.unidades_inventario', 'id')->where('activo', true)],
            'controla_vencimiento' => ['required', 'boolean', ...($consumible ? [] : ['declined'])],
            'controla_lote' => ['required', 'boolean', ...($consumible ? [] : ['declined'])],
            'caracteristicas' => ['present', 'array:'.implode(',', self::TIPOS[is_string($tipo) ? $tipo : ''] ?? [])],
            'caracteristicas.*' => 'nullable|string|max:150',
        ];
        if ($edicion) {
            $reglas['version'] = 'required|string|max:100';
        } else {
            $reglas += [
                'solicitud' => 'required|uuid', 'almacen' => 'required|integer|min:1',
                'cantidad' => 'required|numeric|decimal:0,3|min:0.001|max:99999999',
                'costo' => 'nullable|numeric|decimal:0,4|min:0|max:99999999',
                'vence' => $consumible && $request->boolean('controla_vencimiento') ? 'required|date_format:Y-m-d' : 'prohibited',
                'lote' => $consumible && $request->boolean('controla_lote') ? 'required|string|max:80' : 'prohibited',
            ];
        }
        $d = Validator::make($request->all(), $reglas, [
            'vence.required' => 'Registra el vencimiento o desactiva su control si no corresponde.',
            'lote.required' => 'Registra el número de lote o desactiva su control.',
            'controla_vencimiento.declined' => 'Los objetos y equipos no requieren vencimiento.',
            'controla_lote.declined' => 'Los objetos y equipos no requieren lote de consumo.',
            'caracteristicas.array' => 'Las características no corresponden al tipo de artículo seleccionado.',
        ])->validate();
        $d['nombre'] = Str::squish($d['nombre']);
        abort_if($d['nombre'] === '', 422, 'Escribe el nombre del artículo.');
        $d['barras'] = Str::squish($d['barras'] ?? '') ?: null;
        $d['marca'] = Str::squish($d['marca'] ?? '');
        if (! $edicion && ! empty($d['caracteristicas']['serie'])) {
            abort_unless((float) $d['cantidad'] === 1.0, 422, 'Un equipo con número de serie debe registrarse con cantidad 1.');
        }

        return $d;
    }

    private function guardarPerfil(Connection $db, int $item, array $d): void
    {
        $datos = [
            'tipo' => $d['tipo'], 'controla_vencimiento' => $d['controla_vencimiento'], 'controla_lote' => $d['controla_lote'],
            'caracteristicas' => json_encode((object) array_filter($d['caracteristicas'], fn ($v): bool => $v !== null && $v !== ''), JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ];
        $db->table('clinico_items_almacen_interno')->insertOrIgnore(['item_id' => $item, 'created_at' => now(), ...$datos]);
        $db->table('clinico_items_almacen_interno')->where('item_id', $item)->update($datos);
    }

    public function registrar(Connection $db, Request $request, ?array $permitidos): array
    {
        $d = $this->validar($request, false);
        try {
            return $db->transaction(function () use ($db, $d, $request, $permitidos): array {
                $db->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [$d['solicitud']]);
                $huella = hash('sha256', json_encode($d, JSON_THROW_ON_ERROR));
                $anterior = $db->table('ingresos_stock')->where('solicitud_id', $d['solicitud'])->first();
                if ($anterior) {
                    abort_unless($anterior->usuario_id === $request->user()->id && $anterior->huella === $huella, 409, 'La solicitud ya fue utilizada con otros datos.');
                    $item = $db->table('detalles_ingreso_stock as di')->join('lotes_items as l', 'l.id', '=', 'di.lote_id')->where('di.ingreso_id', $anterior->id)->value('l.item_id');

                    return ['id' => (int) $item, 'ingreso_id' => (int) $anterior->id];
                }
                $baseTipo = in_array($d['tipo'], ['objeto', 'equipo'], true) ? 'PRODUCTO' : 'INSUMO';
                $admision = $baseTipo === 'PRODUCTO' ? 'Productos' : 'Insumos';
                $almacen = self::almacenes($db, $permitidos)->where('a.id', $d['almacen'])->whereJsonContains('a.tipos_item', $admision)
                    ->lockForUpdate()->first(['a.id', 'a.nombre', 's.nombre as sucursal']);
                abort_unless($almacen, 422, 'Selecciona un almacén activo y autorizado que admita '.strtolower($admision).'.');
                $tipo = $db->table('tipos_inventario')->where('tipo_base', $baseTipo)->where('activo', true)->orderBy('nombre')->value('id');
                abort_unless($tipo, 422, 'Falta configurar el tipo de inventario '.strtolower($admision).'.');
                $fechas = ['created_at' => now(), 'updated_at' => now()];
                $clave = 'AI-'.hash('sha256', $baseTipo.'|'.Str::upper(Str::ascii($d['nombre'])));
                $db->table('productos_base')->insertOrIgnore(['nombre' => $d['nombre'], 'clave' => $clave, 'tipo_id' => $tipo, 'estado' => 'ACTIVO', ...$fechas]);
                $base = $db->table('productos_base')->where('clave', $clave)->where('estado', 'ACTIVO')->value('id');
                abort_unless($base, 422, 'El artículo base está inactivo.');
                $unidad = $db->table('unidades_inventario')->where('id', $d['unidad_id'])->value('nombre');
                $item = $db->table('items_inventario')->insertGetId(['producto_base_id' => $base, 'nombre_comercial' => $d['nombre'], 'marca' => $d['marca'],
                    'descripcion' => $d['descripcion'] ?? null, 'presentacion' => $d['caracteristicas']['presentacion'] ?? $unidad,
                    'unidad_id' => $d['unidad_id'], 'codigo_barras' => $d['barras'], 'clave' => (string) Str::uuid(),
                    'precio_1' => null, 'precio_2' => null, 'precio_3' => null, 'estado' => 'ACTIVO', ...$fechas]);
                $this->guardarPerfil($db, $item, $d);
                $numero = isset($d['lote']) ? Str::squish($d['lote']) : null;
                $lote = $db->table('lotes_items')->insertGetId(['item_id' => $item, 'numero' => $numero, 'clave' => $numero === null ? null : Str::upper(Str::ascii($numero)),
                    'vencimiento' => $d['vence'] ?? null, 'precio_1' => null, 'precio_2' => null, 'precio_3' => null, ...$fechas]);
                $costo = $d['costo'] ?? 0;
                $subtotal = round((float) $costo * (float) $d['cantidad'], 2);
                $db->table('existencias_lote')->insert(['lote_id' => $lote, 'almacen_id' => $almacen->id, 'cantidad' => $d['cantidad'], 'fecha_ingreso' => today(), 'costo_unitario' => $costo, ...$fechas]);
                $ingreso = $db->table('ingresos_stock')->insertGetId(['solicitud_id' => $d['solicitud'], 'huella' => $huella, 'fecha' => today(), 'proveedor' => 'Saldo inicial de almacén interno',
                    'almacen_id' => $almacen->id, 'almacen_nombre' => $almacen->sucursal.' - '.$almacen->nombre, 'usuario_id' => $request->user()->id, 'total' => $subtotal, ...$fechas]);
                $db->table('detalles_ingreso_stock')->insert(['ingreso_id' => $ingreso, 'lote_id' => $lote, 'cantidad' => $d['cantidad'], 'costo_unitario' => $costo, 'subtotal' => $subtotal,
                    'datos' => json_encode(['itemId' => $item, 'codigo' => 'ITM-'.str_pad((string) $item, 6, '0', STR_PAD_LEFT), 'producto' => $d['nombre'], 'generico' => $d['nombre'],
                        'categoria' => 'Almacén interno', 'marca' => $d['marca'], 'unidad' => $unidad, 'lote' => $numero, 'vence' => $d['vence'] ?? null,
                        'observacion' => 'Alta de artículo de uso interno', 'precio1' => null, 'precio2' => null, 'precio3' => null], JSON_THROW_ON_ERROR), ...$fechas]);

                return ['id' => $item, 'ingreso_id' => $ingreso];
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(422, 'El código de barras ya está registrado en otro artículo.');
        }
    }

    public function editar(Connection $db, int $item, Request $request, ?array $permitidos): void
    {
        $d = $this->validar($request, true);
        try {
            $db->transaction(function () use ($db, $d, $item, $permitidos): void {
                $actual = $db->table('items_inventario')->where('id', $item)->where('estado', 'ACTIVO')->lockForUpdate()->first();
                abort_unless($actual, 404);
                abort_if($db->table('medicamento_componentes')->where('item_id', $item)->exists(), 422, 'Los medicamentos se administran desde Farmacia.');
                $almacenes = $db->table('existencias_lote as e')->join('lotes_items as l', 'l.id', '=', 'e.lote_id')->where('l.item_id', $item)->distinct()->pluck('e.almacen_id')->map(fn ($id): int => (int) $id)->all();
                abort_unless($permitidos === null || ($almacenes !== [] && array_diff($almacenes, $permitidos) === []), 403, 'El artículo pertenece a otro almacén.');
                abort_unless($actual->updated_at === $d['version'], 409, 'El artículo cambió. Actualiza la lista antes de editarlo.');
                abort_unless($actual->unidad_id === $d['unidad_id'], 422, 'La unidad de las existencias registradas no se puede cambiar.');
                $tipoBase = $db->table('productos_base as p')->join('tipos_inventario as t', 't.id', '=', 'p.tipo_id')->where('p.id', $actual->producto_base_id)->value('t.tipo_base');
                $baseEsperada = in_array($d['tipo'], ['objeto', 'equipo'], true) ? 'PRODUCTO' : 'INSUMO';
                abort_unless($tipoBase === $baseEsperada, 422, 'Conserva un tipo compatible con las existencias: objeto o equipo para productos; higiene, limpieza o insumo para consumibles.');
                abort_if(! $d['controla_vencimiento'] && $db->table('lotes_items')->where('item_id', $item)->whereNotNull('vencimiento')->exists(), 422, 'El artículo tiene lotes con vencimiento registrado. Conserva su control.');
                abort_if(in_array($d['tipo'], ['objeto', 'equipo'], true) && $db->table('lotes_items')->where('item_id', $item)->whereNotNull('numero')->exists(), 422, 'El artículo ya tiene lotes de consumo. Conserva un tipo compatible.');
                $db->table('items_inventario')->where('id', $item)->update(['nombre_comercial' => $d['nombre'], 'marca' => $d['marca'], 'descripcion' => $d['descripcion'] ?? null,
                    'codigo_barras' => $d['barras'], 'updated_at' => now()]);
                $this->guardarPerfil($db, $item, $d);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(422, 'El código de barras ya está registrado en otro artículo.');
        }
    }
}
