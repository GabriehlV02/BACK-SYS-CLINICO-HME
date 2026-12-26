<?php

namespace App\Flows\Farmacia\Http;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Flows\Farmacia\EditarMedicamento;
use App\Flows\Farmacia\RegistrarMedicamento;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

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

    public function store(Request $request, AccesoCompartido $acceso, RegistrarMedicamento $registro): JsonResponse
    {
        $this->conexion($request, $acceso);
        $permitidos = $acceso->almacenesPermitidos();
        $lotes = $request->input('lotes', [['almacen' => $request->input('almacen')]]);
        if ($permitidos !== null && is_array($lotes)) {
            foreach ($lotes as $lote) {
                if (is_array($lote) && isset($lote['almacen'])) {
                    abort_unless(in_array((int) $lote['almacen'], $permitidos, true), 403, 'Solo puedes registrar ítems en tu almacén asignado.');
                }
            }
        }
        $id = $registro->registrar($request->all(), $request->user()->id, $permitidos);

        return response()->json(['ingreso_id' => $id], 201);
    }

    public function show(int $item, Request $request, AccesoCompartido $acceso, EditarMedicamento $editor): JsonResponse
    {
        $db = $this->conexion($request, $acceso);

        return response()->json(['data' => $editor->obtener($db, $item, $acceso->almacenesPermitidos())])->header('Cache-Control', 'private, no-store');
    }

    public function update(int $item, Request $request, AccesoCompartido $acceso, EditarMedicamento $editor): JsonResponse
    {
        $db = $this->conexion($request, $acceso);

        return response()->json(['data' => $editor->guardar($db, $item, $request->all(), $acceso->almacenesPermitidos(), (string) $request->user()->id)])->header('Cache-Control', 'private, no-store');
    }
}
