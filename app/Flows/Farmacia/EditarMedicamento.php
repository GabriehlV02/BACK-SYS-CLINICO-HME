<?php

namespace App\Flows\Farmacia;

use Illuminate\Database\Connection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class EditarMedicamento
{
    /** @param list<int>|null $permitidos @return array<string, mixed> */
    public function obtener(Connection $db, int $item, ?array $permitidos): array
    {
        return $this->presentar($db, $this->registro($db, $item, $permitidos));
    }

    /** @param list<int>|null $permitidos */
    private function registro(Connection $db, int $item, ?array $permitidos, bool $bloquear = false): object
    {
        $registro = $db->table('items_inventario as i')->join('productos_base as p', 'p.id', '=', 'i.producto_base_id')
            ->where('i.id', $item)->where('i.estado', 'ACTIVO')->where('p.estado', 'ACTIVO')
            ->when($bloquear, fn ($q) => $q->lockForUpdate())
            ->first(['i.*', 'p.nombre as generico', 'p.tipo_id', 'p.clasificacion_id']);
        abort_unless($registro, 404, 'El ítem no existe o está inactivo.');
        if ($permitidos !== null) {
            $existencias = $db->table('existencias_lote as e')->join('lotes_items as l', 'l.id', '=', 'e.lote_id')->where('l.item_id', $item);
            abort_unless((clone $existencias)->whereIn('e.almacen_id', $permitidos)->exists(), 403, 'No tienes acceso a este ítem.');
            abort_if((clone $existencias)->whereNotIn('e.almacen_id', $permitidos)->exists(), 403, 'Administración debe editar los ítems compartidos con otros almacenes.');
        }

        return $registro;
    }

    /** @return array<string, mixed> */
    private function presentar(Connection $db, object $registro): array
    {
        $componentes = $db->table('medicamento_componentes')->where('item_id', $registro->id)->orderBy('posicion')
            ->get(['familia_id as familia', 'componente', 'concentracion as valor', 'unidad_concentracion as unidad'])->map(fn (object $c): array => (array) $c)->all();
        $existencias = $db->table('existencias_lote as e')->join('lotes_items as l', 'l.id', '=', 'e.lote_id')
            ->join('almacenes_inventario as a', 'a.id', '=', 'e.almacen_id')->join('sucursales_inventario as s', 's.id', '=', 'a.sucursal_id')
            ->where('l.item_id', $registro->id)->orderBy('e.id')
            ->get(['e.id', 'e.cantidad', 'l.id as loteId', 'a.id as almacen', 'a.nombre as almacenNombre', 's.nombre as sucursal', 'l.numero as lote', 'l.vencimiento'])
            ->map(fn (object $e): array => (array) $e)->all();

        return ['id' => (int) $registro->id, 'nombre' => $registro->nombre_comercial, 'generico' => $registro->generico,
            'laboratorio' => $registro->marca, 'barras' => $registro->codigo_barras, 'descripcion' => $registro->descripcion,
            'presentacion' => $registro->unidad_id, 'componentes' => $componentes,
            'venta1' => $registro->precio_1, 'venta2' => $registro->precio_2, 'existencias' => $existencias,
            'version' => hash('sha256', json_encode([(array) $registro, $componentes, $existencias], JSON_THROW_ON_ERROR))];
    }

    /** @param array<string, mixed> $datos @param list<int>|null $permitidos @return array<string, mixed> */
    public function guardar(Connection $db, int $item, array $datos, ?array $permitidos, string $usuario): array
    {
        try {
            return $db->transaction(function () use ($db, $item, $datos, $permitidos, $usuario): array {
                $actual = $this->registro($db, $item, $permitidos, true);
                $lotes = $db->table('lotes_items')->where('item_id', $item)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $existencias = $db->table('existencias_lote')->whereIn('lote_id', $lotes->keys())
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $datos['barras'] = CamposOpcionalesMedicamento::barras($datos['barras'] ?? null);
                $activo = fn (string $tabla) => Rule::exists('usuarios.'.$tabla, 'id')->where('activo', true);
                $d = Validator::make($datos, [
                    'nombre' => 'required|string|max:150', 'generico' => 'required|string|max:150',
                    'laboratorio' => 'required|string|max:100', 'descripcion' => 'nullable|string|max:1000',
                    'barras' => ['nullable', 'string', 'max:100', Rule::unique('usuarios.items_inventario', 'codigo_barras')->ignore($item)],
                    'presentacion' => ['required', 'uuid', $activo('unidades_inventario')],
                    'componentes' => 'present|array|list|max:20', 'componentes.*' => 'required|array:familia,componente,valor,unidad',
                    'componentes.*.familia' => ['required', 'uuid', $activo('clasificaciones_inventario')],
                    'componentes.*.componente' => 'nullable|string|max:150', 'componentes.*.valor' => 'required|string|max:40',
                    'componentes.*.unidad' => 'required|string|max:40',
                    'venta1' => 'nullable|numeric|decimal:0,2|min:0|max:99999999', 'venta2' => 'nullable|numeric|decimal:0,2|min:0|max:99999999',
                    'version' => 'required|string|size:64', 'lotes' => 'prohibited', 'cantidad' => 'prohibited', 'almacen' => 'prohibited',
                    'existencias' => 'sometimes|array|list|max:200',
                    'existencias.*' => 'required|array:id,cantidad,almacen,almacenNombre,sucursal,loteId,lote,vencimiento',
                    'existencias.*.id' => 'required|integer|min:1|distinct',
                    'existencias.*.lote' => 'sometimes|nullable|string|max:100',
                    'existencias.*.vencimiento' => 'sometimes|nullable|date_format:Y-m-d',
                    'existencias.*.cantidad' => 'required|numeric|decimal:0,3|min:0|max:99999999',
                ])->validate();
                abort_unless(hash_equals($this->presentar($db, $actual)['version'], $d['version']), 409, 'El ítem o sus existencias cambiaron en otra sesión. Cierra y vuelve a abrir la edición.');
                $cambiosLote = [];
                foreach ($d['existencias'] ?? [] as $cambio) {
                    $existencia = $existencias->get($cambio['id']);
                    abort_unless($existencia && ($permitidos === null || in_array((int) $existencia->almacen_id, $permitidos, true)), 403, 'No tienes acceso a estas existencias.');
                    $lote = $lotes->get($existencia->lote_id);
                    $numero = array_key_exists('lote', $cambio) ? CamposOpcionalesMedicamento::lote($cambio['lote']) : $lote->numero;
                    $fecha = array_key_exists('vencimiento', $cambio) ? $cambio['vencimiento'] : $lote->vencimiento;
                    $valores = ['numero' => $numero, 'vencimiento' => $fecha];
                    abort_if(isset($cambiosLote[$lote->id]) && $cambiosLote[$lote->id] !== $valores, 422, 'El mismo lote debe tener el mismo número y vencimiento en todos los almacenes.');
                    $cambiosLote[$lote->id] = $valores;
                    $anterior = (int) round((float) $existencia->cantidad * 1000);
                    $nueva = (int) round((float) $cambio['cantidad'] * 1000);
                    if ($anterior === $nueva) {
                        continue;
                    }
                    abort_unless($db->table('almacenes_inventario as a')->join('sucursales_inventario as s', 's.id', '=', 'a.sucursal_id')
                        ->where('a.id', $existencia->almacen_id)->where('a.activo', true)->where('s.activo', true)->exists(), 422, 'El almacén debe estar activo para ajustar cantidades.');
                    $db->table('ajustes_existencias_farmacia')->insert(['existencia_id' => $existencia->id, 'usuario_id' => $usuario,
                        'cantidad_anterior' => $existencia->cantidad, 'cantidad_nueva' => $cambio['cantidad'], 'created_at' => now(), 'updated_at' => now()]);
                    $db->table('existencias_lote')->where('id', $existencia->id)->update(['cantidad' => $cambio['cantidad'], 'updated_at' => now()]);
                }
                $generico = Str::squish($d['generico']);
                $claveGenerico = Str::upper(Str::ascii($generico));
                $db->table('productos_base')->insertOrIgnore(['clave' => $claveGenerico, 'nombre' => $generico, 'tipo_id' => $actual->tipo_id,
                    'clasificacion_id' => $d['componentes'][0]['familia'] ?? $actual->clasificacion_id, 'estado' => 'ACTIVO', 'created_at' => now(), 'updated_at' => now()]);
                $base = $db->table('productos_base')->where('clave', $claveGenerico)->where('estado', 'ACTIVO')->where('tipo_id', $actual->tipo_id)->value('id');
                abort_unless($base, 422, 'El genérico existe con otro tipo o está inactivo.');
                $presentacion = $db->table('unidades_inventario')->where('id', $d['presentacion'])->value('nombre');
                $potencias = array_map(fn (array $c): string => $c['valor'].' '.$c['unidad'], $d['componentes']);
                $etiqueta = trim($presentacion.' '.implode(' + ', $potencias));
                abort_if(mb_strlen($etiqueta) > 150, 422, 'La presentación y las concentraciones superan 150 caracteres.');
                $nombre = Str::squish($d['nombre']);
                $laboratorio = Str::squish($d['laboratorio']);
                $clave = hash('sha256', json_encode(array_map(fn (string $s): string => Str::upper(Str::ascii(Str::squish($s))), [$nombre, $laboratorio, $etiqueta])));
                $precios = ['precio_1' => $d['venta1'] ?? null, 'precio_2' => $d['venta2'] ?? null];
                $db->table('items_inventario')->where('id', $item)->update([
                    'producto_base_id' => $base, 'nombre_comercial' => $nombre, 'marca' => $laboratorio,
                    'descripcion' => $d['descripcion'] ?? null, 'codigo_barras' => $d['barras'],
                    'unidad_id' => $d['presentacion'], 'presentacion' => $etiqueta, 'clave' => $clave, ...$precios, 'updated_at' => now(),
                ]);
                $db->table('medicamento_componentes')->where('item_id', $item)->delete();
                foreach ($d['componentes'] as $posicion => $componente) {
                    $db->table('medicamento_componentes')->insert(['item_id' => $item, 'posicion' => $posicion + 1, 'familia_id' => $componente['familia'],
                        'componente' => $componente['componente'] ?? null, 'concentracion' => $componente['valor'], 'unidad_concentracion' => $componente['unidad']]);
                }
                $preciosModificados = [];
                foreach ($precios as $campo => $precio) {
                    if (($precio === null) !== ($actual->{$campo} === null) || (float) $precio !== (float) $actual->{$campo}) {
                        $preciosModificados[$campo] = $precio;
                    }
                }
                if ($preciosModificados !== []) {
                    $db->table('lotes_items')->where('item_id', $item)->update([...$preciosModificados, 'updated_at' => now()]);
                }

                foreach ($cambiosLote as $id => $valores) {
                    $lote = $lotes->get($id);
                    if ($lote->numero === $valores['numero'] && $lote->vencimiento === $valores['vencimiento']) {
                        continue;
                    }
                    if ($lote->numero !== $valores['numero']) {
                        $claveLote = $valores['numero'] === null ? null : Str::upper(Str::ascii(Str::squish($valores['numero'])));
                        abort_if($claveLote !== null && $lotes->contains(fn (object $otro): bool => $otro->id !== $id && $otro->clave === $claveLote), 422, 'Ese lote ya está registrado para este medicamento.');
                        $valores['clave'] = $claveLote;
                    }
                    $db->table('lotes_items')->where('item_id', $item)->where('id', $id)->update([...$valores, 'updated_at' => now()]);
                }

                return $this->obtener($db, $item, $permitidos);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(422, 'Ya existe un ítem con ese nombre, laboratorio y presentación, o el código de barras está en uso. El nombre puede repetirse para distintos laboratorios.');
        }
    }
}
