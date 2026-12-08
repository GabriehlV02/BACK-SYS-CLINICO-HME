<?php

namespace App\Http\Controllers;

use App\Flows\Autenticacion\AccesoCompartido;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InventarioCocinaController extends Controller
{
    private function autorizar(Request $request, AccesoCompartido $acceso): void
    {
        app(VentaProductosRecepcionController::class)->autorizar($request, $acceso);
    }

    public function index(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        $this->autorizar($request, $acceso);

        return response()->json(['data' => DB::table('cocina_productos')->orderBy('nombre')->get()->map(fn ($producto) => $this->producto($producto))]);
    }

    private function producto(object $producto): array
    {
        return ['id' => $producto->id, 'nombre' => $producto->nombre, 'stock' => $producto->stock,
            'precio_compra' => $producto->precio_compra, 'precio_venta' => $producto->precio_venta,
            'tiene_foto' => (bool) $producto->foto];
    }

    private function reglasStock(): array
    {
        return ['solicitud_id' => ['required', 'uuid'], 'cantidad' => ['required', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,3'],
            'precio_compra' => ['required', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,2'],
            'precio_venta' => ['required', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,2']];
    }

    public function store(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        $this->autorizar($request, $acceso);
        $datos = $request->validate($this->reglasStock() + ['nombre' => ['required', 'string', 'max:180'], 'foto' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120']]);
        $nombre = trim($datos['nombre']);
        if ($nombre === '') {
            throw ValidationException::withMessages(['nombre' => 'Escribe el nombre del producto.']);
        }
        $huella = hash('sha256', json_encode([$nombre, $datos['cantidad'], $datos['precio_compra'], $datos['precio_venta'], $request->file('foto') ? hash_file('sha256', $request->file('foto')->getRealPath()) : null], JSON_THROW_ON_ERROR));
        if ($repetido = $this->repetido($datos['solicitud_id'], $huella)) {
            return response()->json(['data' => $this->producto($repetido)]);
        }
        $ruta = $request->file('foto')?->store('cocina/productos', 'local');
        try {
            $producto = DB::transaction(function () use ($datos, $nombre, $ruta, $request, $huella) {
                $id = DB::table('cocina_productos')->insertGetId(['nombre' => $nombre, 'stock' => $datos['cantidad'], 'precio_compra' => $datos['precio_compra'], 'precio_venta' => $datos['precio_venta'], 'foto' => $ruta, 'created_at' => now(), 'updated_at' => now()]);
                $this->movimiento($id, 'registro', $datos['cantidad'], $datos, 0, $datos['cantidad'], $request->user()->id, null, $datos['solicitud_id'], $huella);

                return DB::table('cocina_productos')->find($id);
            });
        } catch (\Throwable $error) {
            if ($ruta) {
                Storage::disk('local')->delete($ruta);
            }
            if ($error instanceof QueryException && ($repetido = $this->repetido($datos['solicitud_id'], $huella))) {
                return response()->json(['data' => $this->producto($repetido)]);
            }
            throw $error;
        }

        return response()->json(['data' => $this->producto($producto)], 201);
    }

    public function stock(Request $request, int $producto, AccesoCompartido $acceso): JsonResponse
    {
        $this->autorizar($request, $acceso);
        $datos = $request->validate($this->reglasStock());
        $huella = hash('sha256', json_encode([$producto, $datos['cantidad'], $datos['precio_compra'], $datos['precio_venta']], JSON_THROW_ON_ERROR));
        $actualizado = DB::transaction(function () use ($producto, $datos, $request, $huella) {
            $item = DB::table('cocina_productos')->where('id', $producto)->lockForUpdate()->first();
            abort_unless($item, 404);
            if ($repetido = $this->repetido($datos['solicitud_id'], $huella)) {
                return $repetido;
            }
            $resultado = round((float) $item->stock + (float) $datos['cantidad'], 3);
            if ($resultado > 1000000000) {
                throw ValidationException::withMessages(['cantidad' => 'La carga supera el máximo de existencias permitido.']);
            }
            DB::table('cocina_productos')->where('id', $producto)->update(['stock' => $resultado, 'precio_compra' => $datos['precio_compra'], 'precio_venta' => $datos['precio_venta'], 'updated_at' => now()]);
            $this->movimiento($producto, 'recarga', $datos['cantidad'], $datos, $item->stock, $resultado, $request->user()->id, null, $datos['solicitud_id'], $huella);

            return DB::table('cocina_productos')->find($producto);
        });

        return response()->json(['data' => $this->producto($actualizado)]);
    }

    private function repetido(string $solicitud, string $huella): ?object
    {
        $movimiento = DB::table('cocina_movimientos_propios')->where('solicitud_id', $solicitud)->first();
        if (! $movimiento) {
            return null;
        }
        abort_unless(hash_equals($movimiento->huella, $huella), 409, 'Esta operación ya se guardó con otros datos. Actualiza el inventario antes de continuar.');

        return DB::table('cocina_productos')->find($movimiento->producto_id);
    }

    private function movimiento(int $producto, string $tipo, float|string $cantidad, array $precios, float|string $anterior, float|string $resultado, string $usuario, ?string $venta = null, ?string $solicitud = null, ?string $huella = null): void
    {
        DB::table('cocina_movimientos_propios')->insert(['producto_id' => $producto, 'tipo' => $tipo, 'cantidad' => $cantidad,
            'precio_unitario' => $precios['precio_compra'], 'precio_venta' => $precios['precio_venta'], 'stock_anterior' => $anterior,
            'stock_resultante' => $resultado, 'creado_por' => $usuario, 'venta_id' => $venta, 'solicitud_id' => $solicitud, 'huella' => $huella, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function foto(Request $request, int $producto, AccesoCompartido $acceso)
    {
        $this->autorizar($request, $acceso);
        $ruta = DB::table('cocina_productos')->where('id', $producto)->value('foto');
        abort_unless($ruta && Storage::disk('local')->exists($ruta), 404);

        return Storage::disk('local')->response($ruta, null, ['Cache-Control' => 'private, max-age=300', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function vender(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        $this->autorizar($request, $acceso);
        $datos = $request->validate(['solicitud_id' => ['required', 'uuid'], 'a_cuenta' => ['required', 'boolean'],
            'usuario_deudor_id' => ['nullable', 'uuid', 'required_if:a_cuenta,true'],
            'metodo' => ['nullable', Rule::in(['Efectivo', 'QR', 'Tarjeta', 'Transferencia']), 'required_if:a_cuenta,false'],
            'detalles' => ['required', 'array', 'min:1', 'max:100'], 'detalles.*.producto_id' => ['required', 'integer', 'min:1', 'distinct'],
            'detalles.*.cantidad' => ['required', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,3'],
            'detalles.*.precio_unitario' => ['required', 'numeric', 'gt:0', 'decimal:0,2']]);
        $personal = null;
        if ($datos['a_cuenta']) {
            $personal = $acceso->conexion()->table('usuarios_sistema')->where('id', $datos['usuario_deudor_id'])->where('estado', 'ACTIVO')->where('tipo_usuario', 'EMPRESA')->first();
            if (! $personal) {
                throw ValidationException::withMessages(['usuario_deudor_id' => 'Selecciona un usuario activo del sistema.']);
            }
        }
        $huella = hash('sha256', json_encode($datos, JSON_THROW_ON_ERROR));
        $venta = DB::transaction(function () use ($request, $datos, $personal, $huella) {
            $id = (string) Str::uuid();
            $creada = DB::table('cocina_ventas_propias')->insertOrIgnore(['id' => $id, 'solicitud_id' => $datos['solicitud_id'], 'huella' => $huella,
                'codigo' => 'COC-'.strtoupper(str_replace('-', '', $id)), 'total' => 0, 'a_cuenta' => $datos['a_cuenta'], 'metodo' => $datos['a_cuenta'] ? null : $datos['metodo'],
                'usuario_deudor_id' => $personal?->id, 'nombre_personal' => $personal ? trim($personal->nombres.' '.($personal->apellidos ?? '')) : null,
                'creado_por' => $request->user()->id, 'detalles' => '[]', 'created_at' => now(), 'updated_at' => now()]);
            if (! $creada) {
                $anterior = DB::table('cocina_ventas_propias')->where('solicitud_id', $datos['solicitud_id'])->first();
                abort_unless($anterior && hash_equals($anterior->huella, $huella), 409, 'Esta solicitud ya se utilizó para otra venta.');

                return $anterior;
            }
            $totalCentavos = 0;
            $detalles = [];
            foreach (collect($datos['detalles'])->sortBy('producto_id') as $linea) {
                $item = DB::table('cocina_productos')->where('id', $linea['producto_id'])->lockForUpdate()->first();
                if (! $item) {
                    throw ValidationException::withMessages(['detalles' => 'Uno de los productos ya no está disponible.']);
                }
                if (round((float) $linea['precio_unitario'] * 100) !== round((float) $item->precio_venta * 100)) {
                    throw ValidationException::withMessages(['detalles' => "Cambió el precio de {$item->nombre}. Actualiza los productos antes de registrar la venta."]);
                }
                $cantidad = (float) $linea['cantidad'];
                if ($cantidad > (float) $item->stock) {
                    throw ValidationException::withMessages(['detalles' => "Stock insuficiente de {$item->nombre}."]);
                }
                $restante = round((float) $item->stock - $cantidad, 3);
                $importe = (int) round($cantidad * (float) $item->precio_venta * 100);
                $totalCentavos += $importe;
                DB::table('cocina_productos')->where('id', $item->id)->update(['stock' => $restante, 'updated_at' => now()]);
                $this->movimiento($item->id, 'venta', $cantidad, (array) $item, $item->stock, $restante, $request->user()->id, $id);
                $detalles[] = ['producto_id' => $item->id, 'nombre' => $item->nombre, 'cantidad' => $cantidad, 'precio_unitario' => $item->precio_venta, 'total' => $importe / 100];
            }
            if ($totalCentavos <= 0 || $totalCentavos > 99999999999999) {
                throw ValidationException::withMessages(['detalles' => 'El total de la venta no es válido.']);
            }
            DB::table('cocina_ventas_propias')->where('id', $id)->update(['total' => $totalCentavos / 100, 'detalles' => json_encode($detalles, JSON_THROW_ON_ERROR)]);

            return DB::table('cocina_ventas_propias')->find($id);
        });

        return response()->json(['data' => $venta], 201);
    }

    public function ventas(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        $this->autorizar($request, $acceso);

        return response()->json(DB::table('cocina_ventas_propias')->orderByDesc('created_at')->paginate(10));
    }

    public function cuentas(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        $this->autorizar($request, $acceso);

        return response()->json(DB::table('cocina_ventas_propias')->where('a_cuenta', true)->selectRaw('id as venta_id, usuario_deudor_id as usuario_id, nombre_personal, total as saldo, codigo, created_at')->orderByDesc('created_at')->paginate(10));
    }

    private function periodoReporte(Request $request): array
    {
        return $request->validate(['desde' => ['required', 'date_format:Y-m-d'], 'hasta' => ['required', 'date_format:Y-m-d', 'after_or_equal:desde'], 'exportar' => ['sometimes', 'boolean']]);
    }

    public function reporteVentas(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        $this->autorizar($request, $acceso);
        $periodo = $this->periodoReporte($request);
        $base = DB::table('cocina_ventas_propias')->whereDate('created_at', '>=', $periodo['desde'])->whereDate('created_at', '<=', $periodo['hasta']);
        $sumas = 'COUNT(*) as ventas, COALESCE(SUM(total), 0) as total, COALESCE(SUM(CASE WHEN a_cuenta THEN total ELSE 0 END), 0) as a_cuenta, COALESCE(SUM(CASE WHEN a_cuenta THEN 0 ELSE total END), 0) as pagado';
        $resumen = (clone $base)->selectRaw($sumas)->first();
        $consulta = (clone $base)->selectRaw('DATE(created_at) as fecha, '.$sumas)->groupByRaw('DATE(created_at)')->orderByDesc('fecha');
        $respuesta = $request->boolean('exportar') ? ['data' => $consulta->get()] : $consulta->paginate(10)->toArray();

        return response()->json([...$respuesta, 'resumen' => $resumen]);
    }

    public function reporteCompras(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        $this->autorizar($request, $acceso);
        $periodo = $this->periodoReporte($request);
        $base = DB::table('cocina_movimientos_propios as m')->join('cocina_productos as p', 'p.id', '=', 'm.producto_id')
            ->whereIn('m.tipo', ['registro', 'recarga'])->whereDate('m.created_at', '>=', $periodo['desde'])->whereDate('m.created_at', '<=', $periodo['hasta']);
        $resumen = (clone $base)->selectRaw('COUNT(*) as cargas, COALESCE(SUM(m.cantidad), 0) as cantidad, COALESCE(SUM(ROUND(m.cantidad * m.precio_unitario, 2)), 0) as total')->first();
        $consulta = (clone $base)->select(['m.id', 'm.created_at as fecha', 'm.tipo', 'p.nombre', 'm.producto_id', 'm.cantidad', 'm.precio_unitario', 'm.precio_venta', 'm.stock_anterior', 'm.stock_resultante'])
            ->selectRaw('ROUND(m.cantidad * m.precio_unitario, 2) as total')->orderByDesc('m.created_at')->orderByDesc('m.id');
        $respuesta = $request->boolean('exportar') ? ['data' => $consulta->get()] : $consulta->paginate(10)->toArray();

        return response()->json([...$respuesta, 'resumen' => $resumen]);
    }
}
