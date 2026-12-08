<?php

namespace App\Flows\Farmacia\Http;

use App\Flows\Farmacia\CatalogoCompartido;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CatalogoCompartidoController extends Controller
{
    public function __invoke(Request $request, CatalogoCompartido $catalogo): JsonResponse
    {
        $datos = $request->validate(['almacen_id' => ['nullable', 'integer', 'min:1'], 'solo_vendibles' => ['sometimes', 'boolean']]);

        return response()->json(['data' => $catalogo->obtener(isset($datos['almacen_id']) ? (int) $datos['almacen_id'] : null, $request->boolean('solo_vendibles'))])->header('Cache-Control', 'no-store');
    }
}
