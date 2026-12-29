<?php

namespace App\Http\Controllers;

use App\Flows\Atenciones\PrescripcionesConsulta;
use App\Flows\Atenciones\SincronizarOrdenVenta;
use App\Flows\Autenticacion\AccesoCompartido;
use App\Flows\Laboratorio\OperacionLaboratorio;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class VentaProductosRecepcionController extends Controller
{
    public function autorizar(Request $request, AccesoCompartido $acceso): bool
    {
        $id = $request->user()->id;
        $admin = $acceso->esAdministrador($id);
        $permitido = $acceso->conexion()->table('rol_usuario as ru')
            ->join('roles as r', 'r.id', '=', 'ru.rol_id')
            ->join('rol_sistema as rs', 'rs.rol_id', '=', 'r.id')
            ->join('sistemas as s', 's.id', '=', 'rs.sistema_id')
            ->join('permiso_rol as pr', 'pr.rol_id', '=', 'r.id')
            ->join('permisos as p', 'p.id', '=', 'pr.permiso_id')
            ->where('ru.usuario_id', $id)->where('r.activo', true)
            ->where('s.codigo', 'CONTABLE')->where('s.activo', true)
            ->whereColumn('p.sistema_id', 's.id')->where('p.activo', true)
            ->where('p.codigo', 'VENTAS_REGISTRAR')->exists();
        abort_unless($admin || $permitido, 403, 'No tienes permiso para registrar ventas.');

        return $admin;
    }

    private function cajas(Connection $db, string $id, bool $admin)
    {
        return $db->table('cajas as c')->join('sucursales_inventario as s', 's.id', '=', 'c.sucursal_id')
            ->where('c.activo', true)->where('s.activo', true)
            ->when(! $admin, fn ($q) => $q->whereExists(fn ($q) => $q->selectRaw('1')->from('caja_usuario as cu')->whereColumn('cu.caja_id', 'c.id')->where('cu.usuario_id', $id))
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('sucursal_usuario as su')->whereColumn('su.sucursal_id', 's.id')->where('su.usuario_id', $id)));
    }

    private function asignacionesVenta(Connection $db, string $usuarioId)
    {
        return $this->cajas($db, $usuarioId, false)
            ->join('almacen_caja as ac', 'ac.caja_id', '=', 'c.id')
            ->join('almacenes_inventario as a', 'a.id', '=', 'ac.almacen_id')
            ->where('a.activo', true)->whereColumn('a.sucursal_id', 's.id')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('almacen_usuario as au')->whereColumn('au.almacen_id', 'a.id')->where('au.usuario_id', $usuarioId))
            ->select('c.id as caja_id', 'a.id as almacen_id')->distinct()->get();
    }

    public function opciones(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        $admin = $this->autorizar($request, $acceso);
        $db = $acceso->conexion();
        $id = $request->user()->id;
        $cajas = $this->cajas($db, $id, $admin)->orderBy('s.nombre')->orderBy('c.nombre')
            ->get(['c.id', 'c.nombre', 'c.codigo', 'c.sucursal_id', 's.nombre as sucursal']);
        $almacenes = $db->table('almacen_caja as ac')->join('almacenes_inventario as a', 'a.id', '=', 'ac.almacen_id')
            ->whereIn('ac.caja_id', $cajas->pluck('id'))->where('a.activo', true)
            ->when(! $admin, fn ($q) => $q->whereExists(fn ($q) => $q->selectRaw('1')->from('almacen_usuario as au')->whereColumn('au.almacen_id', 'a.id')->where('au.usuario_id', $id)))
            ->orderBy('a.nombre')->get(['ac.caja_id', 'a.id', 'a.nombre']);

        $asignaciones = $this->asignacionesVenta($db, $id);

        return response()->json(['data' => $cajas->map(fn ($caja) => ['id' => $caja->id, 'nombre' => $caja->nombre, 'codigo' => $caja->codigo, 'sucursal_id' => $caja->sucursal_id, 'sucursal' => $caja->sucursal, 'almacenes' => $almacenes->where('caja_id', $caja->id)->values()]), 'asignacion_usuario' => $asignaciones->count() === 1 ? $asignaciones->first() : null, 'cantidad_asignaciones' => $asignaciones->count()]);
    }

    public function reportePropio(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        $usuarioId = $request->user()->id;
        if (! $acceso->esAdministrador($usuarioId)) {
            $acceso->exigir($usuarioId, 'RECEPCION_CAJA_VER');
        }
        $datos = $request->validate([
            'fecha_desde' => ['nullable', 'date_format:Y-m-d'],
            'fecha_hasta' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('fecha_desde'), 'after_or_equal:fecha_desde')],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $db = $acceso->conexion();
        $zona = config('app.timezone');
        $consulta = $db->table('carritos_venta as v')
            ->where('v.usuario_sistema_id', $usuarioId)
            ->where('v.estado', 'COMPLETADA')
            ->whereNotNull('v.cobrada_en')
            ->when($datos['fecha_desde'] ?? null, fn ($query, string $desde) => $query->where('v.cobrada_en', '>=', $desde.' 00:00:00'))
            ->when($datos['fecha_hasta'] ?? null, fn ($query, string $hasta) => $query->where('v.cobrada_en', '<', Carbon::parse($hasta, $zona)->addDay()->toDateString().' 00:00:00'));
        $resumen = (clone $consulta)->selectRaw('COALESCE(SUM(v.total), 0) AS monto, MAX(v.cobrada_en) AS ultima')->first();
        $ventas = $consulta->leftJoin('clientes as c', 'c.id', '=', 'v.cliente_id')
            ->orderByDesc('v.cobrada_en')->orderByDesc('v.id')->paginate(50, [
                'v.id', 'v.codigo', 'v.subtotal', 'v.descuento', 'v.total', 'v.cobrada_en',
                'c.nit_ci', 'c.nombre_razon_social', 'c.telefono', 'c.correo',
            ]);
        $detalles = $db->table('carrito_venta_detalles')->whereIn('carrito_venta_id', $ventas->getCollection()->pluck('id'))
            ->orderBy('created_at')->orderBy('id')
            ->get(['id', 'carrito_venta_id', 'codigo_item', 'nombre_item', 'cantidad', 'precio_unitario', 'total'])->groupBy('carrito_venta_id');
        $formatearFecha = fn (string $fecha): string => Carbon::parse($fecha, $zona)->toIso8601String();

        return response()->json([
            'data' => $ventas->getCollection()->map(fn (object $venta): array => [
                'id' => $venta->id, 'codigo' => $venta->codigo, 'subtotal' => $venta->subtotal,
                'descuento' => $venta->descuento, 'total' => $venta->total,
                'cobrada_en' => $formatearFecha($venta->cobrada_en),
                'cliente' => ['nit_ci' => $venta->nit_ci, 'nombre_razon_social' => $venta->nombre_razon_social ?? 'PÚBLICO GENERAL', 'telefono' => $venta->telefono, 'correo' => $venta->correo],
                'detalles' => $detalles->get($venta->id, collect())->values(),
            ]),
            'total' => $ventas->total(),
            'last_page' => $ventas->lastPage(),
            'monto' => $resumen->monto,
            'ultima' => $resumen->ultima ? $formatearFecha($resumen->ultima) : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function historial(Request $request, string $cliente, AccesoCompartido $acceso, PrescripcionesConsulta $prescripciones): JsonResponse
    {
        $this->autorizar($request, $acceso);
        $db = $acceso->conexion();
        abort_unless($db->table('clientes')->where('id', $cliente)->exists(), 404);
        $ventas = $db->table('carritos_venta as v')
            ->leftJoin('sucursales_inventario as s', 's.id', '=', 'v.sucursal_id')
            ->leftJoin('cajas as c', 'c.id', '=', 'v.caja_id')
            ->leftJoin('usuarios_sistema as u', 'u.id', '=', 'v.usuario_sistema_id')
            ->leftJoin('ventas_clinicas_solicitudes as vs', 'vs.venta_id', '=', 'v.id')
            ->where('v.cliente_id', $cliente)
            ->whereIn('v.estado', ['COMPLETADA', 'ANULADA', 'BORRADOR'])
            ->orderByDesc('v.created_at')->orderByDesc('v.id')
            ->get(['v.id', 'v.codigo', 'v.estado', 'v.total', 'v.cobrada_en', 'v.created_at', 's.nombre as sucursal', 'c.nombre as caja', 'u.nombres as cajero_nombres', 'u.apellidos as cajero_apellidos', 'vs.pagos', 'vs.cambio']);
        $detalles = $db->table('carrito_venta_detalles')->whereIn('carrito_venta_id', $ventas->pluck('id'))
            ->orderBy('created_at')->orderBy('id')->get(['carrito_venta_id', 'nombre_item', 'cantidad', 'precio_unitario', 'total'])->groupBy('carrito_venta_id');

        $pacienteId = $db->table('clientes')->where('id', $cliente)->first()?->paciente_id ?? null;

        return response()->json(['prescripciones' => $pacienteId ? $prescripciones->historial($pacienteId, $db) : [], 'data' => $ventas->map(function ($venta) use ($detalles): array {
            $pagos = $venta->pagos ? json_decode($venta->pagos, true, 512, JSON_THROW_ON_ERROR) : null;

            return [
                'id' => $venta->id, 'codigo' => $venta->codigo, 'estado' => $venta->estado, 'total' => $venta->total,
                'fecha' => $venta->cobrada_en ?? $venta->created_at, 'sucursal' => $venta->sucursal, 'caja' => $venta->caja,
                'cajero' => trim(($venta->cajero_nombres ?? '').' '.($venta->cajero_apellidos ?? '')),
                'pagos' => $pagos, 'cambio' => $venta->cambio,
                'detalles' => $detalles->get($venta->id, collect())->values(),
            ];
        })]);
    }

    public function personalCocina(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        $this->autorizar($request, $acceso);
        $datos = $request->validate(['buscar' => ['required', 'string', 'min:2', 'max:100']]);
        $buscar = '%'.mb_strtolower(trim($datos['buscar'])).'%';
        $personal = $acceso->conexion()->table('usuarios_sistema')->where('estado', 'ACTIVO')->where('tipo_usuario', 'EMPRESA')
            ->where(fn ($q) => $q->whereRaw("LOWER(nombres || ' ' || COALESCE(apellidos, '')) LIKE ?", [$buscar])
                ->orWhereRaw('LOWER(usuario) LIKE ?', [$buscar])->orWhere('ci', 'like', $buscar))
            ->orderBy('nombres')->orderBy('id')->limit(20)->get(['id', 'nombres', 'apellidos', 'usuario', 'ci']);

        return response()->json(['data' => $personal]);
    }

    public function cuentasCocina(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        $admin = $this->autorizar($request, $acceso);
        $db = $acceso->conexion();
        $cajas = $this->cajas($db, $request->user()->id, $admin)->pluck('c.id');
        $cuentas = $db->table('cocina_cuentas as cc')->join('carritos_venta as v', 'v.id', '=', 'cc.venta_id')
            ->whereIn('v.caja_id', $cajas)->where('v.estado', 'A_CUENTA')->where('cc.saldo', '>', 0)
            ->orderByDesc('cc.created_at')->paginate(30, ['cc.venta_id', 'cc.usuario_id', 'cc.nombre_personal', 'cc.monto', 'cc.saldo', 'cc.created_at', 'v.codigo']);

        return response()->json($cuentas);
    }

    public function store(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        return $this->registrar($request, $acceso, false);
    }

    public function preventa(Request $request, AccesoCompartido $acceso): JsonResponse
    {
        return $this->registrar($request, $acceso, true);
    }

    public function consultarPreventa(Request $request, string $preventa, AccesoCompartido $acceso): JsonResponse
    {
        $admin = $this->autorizar($request, $acceso);
        $db = $acceso->conexion();
        $registro = $db->table('preventas_clinicas as p')->join('carritos_venta as v', 'v.id', '=', 'p.id')->where('p.id', $preventa)->first(['p.*', 'v.caja_id', 'v.estado', 'v.codigo', 'v.cliente_id']) ?? abort(404);
        abort_unless($this->cajas($db, $request->user()->id, $admin)->where('c.id', $registro->caja_id)->exists(), 403);
        abort_unless($registro->estado === 'BORRADOR', 409, 'Esta preventa ya fue cobrada o anulada.');
        $datos = json_decode($registro->datos, true, 512, JSON_THROW_ON_ERROR);
        $almacen = $db->table('almacen_caja as ac')->join('almacenes_inventario as a', 'a.id', '=', 'ac.almacen_id')->where('ac.caja_id', $registro->caja_id)->where('a.id', $datos['almacen_id'])->where('a.activo', true);
        if (! $admin) {
            $almacen->whereExists(fn ($q) => $q->selectRaw('1')->from('almacen_usuario as au')->whereColumn('au.almacen_id', 'a.id')->where('au.usuario_id', $request->user()->id));
        }
        abort_unless($almacen->exists(), 403, 'No tienes acceso al almacén de esta preventa.');

        return response()->json(['data' => [...$datos, 'id' => $registro->id, 'codigo' => $registro->codigo, 'revision' => $registro->revision]])->header('Cache-Control', 'no-store');
    }

    private function registrar(Request $request, AccesoCompartido $acceso, bool $esPreventa): JsonResponse
    {
        $admin = $this->autorizar($request, $acceso);
        if ($request->boolean('usar_asignacion_usuario')) {
            $asignaciones = $this->asignacionesVenta($acceso->conexion(), $request->user()->id);
            if ($asignaciones->count() !== 1) {
                throw ValidationException::withMessages(['caja_id' => 'El usuario debe tener una sola caja y almacén asignados para este cobro.']);
            }
            $request->merge(['caja_id' => $asignaciones->first()->caja_id, 'almacen_id' => $asignaciones->first()->almacen_id]);
        }
        $datos = $request->validate([
            'solicitud_id' => ['required', 'uuid'], 'cliente_id' => ['required_unless:origen,cocina', 'nullable', 'uuid'],
            'origen' => ['sometimes', Rule::in(['cocina', 'farmacia'])],
            'preventa_id' => ['nullable', 'uuid'],
            'laboratorio' => ['sometimes', 'array:pacienteId,medico,profesionalId,indicaciones,prioridad'],
            'laboratorio.pacienteId' => ['required_with:laboratorio', 'uuid'],
            'laboratorio.medico' => ['nullable', 'string', 'max:250'],
            'laboratorio.profesionalId' => ['nullable', 'uuid'],
            'laboratorio.indicaciones' => ['nullable', 'string', 'max:3000'],
            'laboratorio.prioridad' => ['sometimes', 'in:normal,urgente'],
            'preventa_revision' => ['required_with:preventa_id', 'integer', 'min:1'],
            'a_cuenta' => ['sometimes', 'boolean'],
            'usuario_deudor_id' => ['required_if:a_cuenta,true', 'nullable', 'uuid'],
            'caja_id' => ['required', 'integer'], 'almacen_id' => ['required', 'integer'],
            'descuento' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'detalles' => ['required', 'array', 'min:1', 'max:100'],
            'detalles.*.item_id' => ['required_without:detalles.*.servicio_id', 'integer', 'distinct'],
            'detalles.*.servicio_id' => ['required_without:detalles.*.item_id', 'integer', 'distinct'],
            'detalles.*.cita_id' => ['sometimes', 'integer', 'min:1', 'distinct'],
            'detalles.*.prescripcion_id' => ['sometimes', 'string', 'size:64', 'distinct'],
            'detalles.*.lote_id' => ['nullable', 'integer', 'min:1'],
            'detalles.*.cantidad' => ['required', 'integer', 'min:1', 'max:100000'],
            'detalles.*.precio_unitario' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'pagos' => ['present', 'array', 'max:10'],
            'pagos.*.metodo' => ['required', Rule::in(['Efectivo', 'QR', 'Tarjeta', 'Transferencia'])],
            'pagos.*.monto' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
        ]);
        $aCuenta = (bool) ($datos['a_cuenta'] ?? false);
        if ($aCuenta && ($datos['origen'] ?? null) !== 'cocina') {
            throw ValidationException::withMessages(['a_cuenta' => 'La venta a cuenta solo está disponible en Cocina.']);
        }
        if ($aCuenta && count($datos['pagos']) > 0) {
            throw ValidationException::withMessages(['pagos' => 'La venta a cuenta no debe incluir pagos.']);
        }
        if (! $esPreventa && ! $aCuenta && count($datos['pagos']) === 0) {
            throw ValidationException::withMessages(['pagos' => 'Registra el pago de la venta.']);
        }
        if ($esPreventa && ($aCuenta || count($datos['pagos']) > 0)) {
            throw ValidationException::withMessages(['pagos' => 'La preventa no debe registrar pagos ni deudas.']);
        }
        foreach ($datos['detalles'] as $linea) {
            if (isset($linea['servicio_id'], $linea['lote_id'])) {
                throw ValidationException::withMessages(['detalles' => 'Los servicios no admiten selección de lote.']);
            }
            if (($datos['origen'] ?? null) === 'cocina' && isset($linea['servicio_id'])) {
                throw ValidationException::withMessages(['detalles' => 'Las ventas de cocina al público general solo admiten productos e insumos.']);
            }
            if (isset($linea['item_id'], $linea['servicio_id'])) {
                throw ValidationException::withMessages(['detalles' => 'Cada línea debe corresponder a un producto o a un servicio.']);
            }
        }
        $db = $acceso->conexion();
        $usuarioId = $request->user()->id;
        if (($datos['origen'] ?? null) === 'cocina') {
            $datos['cliente_id'] = 'f02bce78-9354-4dce-b8cf-23974c16ee34';
        }
        if (isset($datos['laboratorio'])) {
            abort_if($esPreventa || isset($datos['origen']) || collect($datos['detalles'])->contains(fn (array $linea): bool => ! isset($linea['servicio_id']) || isset($linea['prescripcion_id']) || isset($linea['cita_id']) || (int) $linea['cantidad'] !== 1), 422, 'Selecciona únicamente exámenes individuales de laboratorio.');
        }
        $huella = hash('sha256', json_encode($datos, JSON_THROW_ON_ERROR));
        $venta = DB::transaction(fn () => $db->transaction(function () use ($db, $datos, $usuarioId, $admin, $huella, $aCuenta, $esPreventa) {
            $db->table('usuarios_sistema')->where('id', $usuarioId)->lockForUpdate()->first();
            $existente = $esPreventa ? null : $db->table('ventas_clinicas_solicitudes')->where('solicitud_id', $datos['solicitud_id'])->first();
            if ($existente) {
                abort_unless($existente->usuario_id === $usuarioId && hash_equals($existente->huella, $huella), 409, 'Esta solicitud ya fue utilizada con otros datos.');

                if (isset($datos['laboratorio']) && ! DB::table('laboratorio_solicitudes')->where('id', $datos['solicitud_id'])->where('consulta_id', 'venta-'.$existente->venta_id)->exists()) {
                    $this->registrarLaboratorio($datos, $existente->venta_id, $usuarioId);
                }

                return $db->table('carritos_venta')->where('id', $existente->venta_id)->first();
            }
            $caja = $this->cajas($db, $usuarioId, $admin)->where('c.id', $datos['caja_id'])->first(['c.id', 'c.sucursal_id', 'c.tipos_item']);
            abort_unless($caja, 403, 'No tienes acceso a esta caja o sucursal.');
            $almacen = $db->table('almacen_caja as ac')->join('almacenes_inventario as a', 'a.id', '=', 'ac.almacen_id')
                ->where('ac.caja_id', $caja->id)->where('a.id', $datos['almacen_id'])->where('a.activo', true)->where('a.sucursal_id', $caja->sucursal_id)
                ->when(! $admin, fn ($q) => $q->whereExists(fn ($q) => $q->selectRaw('1')->from('almacen_usuario as au')->whereColumn('au.almacen_id', 'a.id')->where('au.usuario_id', $usuarioId)))->first();
            abort_unless($almacen, 403, 'No tienes acceso al almacén seleccionado.');
            if ($esPreventa) {
                $reintento = $db->table('preventas_clinicas')->where(fn ($q) => $q->where('solicitud_id', $datos['solicitud_id'])->orWhere('ultima_solicitud_id', $datos['solicitud_id']))->first();
                if ($reintento) {
                    abort_unless($reintento->actualizado_por === $usuarioId && hash_equals($reintento->huella, $huella), 409, 'Esta solicitud ya fue utilizada con otros datos.');

                    return $db->table('carritos_venta')->where('id', $reintento->id)->first();
                }
            }
            $preventa = null;
            $registroPreventa = null;
            if (! empty($datos['preventa_id'])) {
                $registroPreventa = $db->table('preventas_clinicas')->where('id', $datos['preventa_id'])->lockForUpdate()->first() ?? abort(404);
                $preventa = $db->table('carritos_venta')->where('id', $registroPreventa->id)->lockForUpdate()->first() ?? abort(404);
                abort_unless($preventa->estado === 'BORRADOR' && (int) $registroPreventa->revision === (int) $datos['preventa_revision'], 409, 'La preventa cambió o ya fue cobrada. Vuelve a cargarla.');
                abort_unless((int) $preventa->caja_id === (int) $caja->id && $preventa->cliente_id === $datos['cliente_id'], 422, 'Conserva el paciente y la caja de esta preventa.');
            }
            if ($aCuenta) {
                $deudor = $db->table('usuarios_sistema')->where('id', $datos['usuario_deudor_id'])
                    ->where('estado', 'ACTIVO')->where('tipo_usuario', 'EMPRESA')->first();
                if (! $deudor) {
                    throw ValidationException::withMessages(['usuario_deudor_id' => 'Selecciona un usuario activo del personal.']);
                }
            }
            if (($datos['origen'] ?? null) === 'cocina') {
                $db->table('clientes')->insertOrIgnore([
                    'id' => $datos['cliente_id'],
                    'nombre_razon_social' => 'Público general - Cocina',
                    'activo' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            abort_unless($db->table('clientes')->where('id', $datos['cliente_id'])->exists(), 422, 'Selecciona un paciente vinculado al contable.');
            $lineas = collect($datos['detalles'])->sortBy(fn ($linea) => ($linea['servicio_id'] ?? 0).':'.($linea['item_id'] ?? 0))->values();
            $servicioIds = $lineas->pluck('servicio_id')->filter()->values();
            $servicios = $servicioIds->isEmpty() ? collect() : $db->table('servicios as s')->join('tipos_inventario as t', 't.id', '=', 's.tipo_id')
                ->leftJoin('categorias_inventario as c', 'c.id', '=', 's.categoria_id')
                ->whereIn('s.id', $servicioIds)->where('s.estado', 'ACTIVO')->where('t.activo', true)->where('t.tipo_base', 'SERVICIO')
                ->get(['s.id', 's.nombre', 's.precio_venta', 't.nombre as tipo_servicio', 'c.nombre as categoria'])->keyBy('id');
            $pacienteId = null;
            if ($servicioIds->isNotEmpty()) {
                $pacienteId = $db->table('clientes')->where('id', $datos['cliente_id'])->value('paciente_id');
                abort_unless($pacienteId && DB::table('pacientes')->where('id', $pacienteId)->exists(), 422, 'Selecciona un paciente clínico vinculado al cliente.');
            }
            $items = $db->table('items_inventario as i')->join('productos_base as g', 'g.id', '=', 'i.producto_base_id')->join('tipos_inventario as t', 't.id', '=', 'g.tipo_id')
                ->whereIn('i.id', $lineas->pluck('item_id'))->where('i.estado', 'ACTIVO')->where('g.estado', 'ACTIVO')->where('t.activo', true)->whereIn('t.tipo_base', ['PRODUCTO', 'INSUMO'])
                ->get(['i.id', 'i.nombre_comercial', 'i.precio_1', 't.tipo_base'])->keyBy('id');
            $subtotal = 0;
            foreach ($lineas as $linea) {
                if (isset($linea['prescripcion_id'])) {
                    abort_if($esPreventa || $aCuenta || isset($linea['cita_id']), 422, 'Las prescripciones se cobran directamente, sin preventa ni venta a cuenta.');
                    $pacientePrescripcion = $db->table('clientes')->where('id', $datos['cliente_id'])->value('paciente_id');
                    app(PrescripcionesConsulta::class)->verificarCobro($linea, $pacientePrescripcion ?? '');
                    abort_if($db->table('cobros_prescripciones_consulta')->where('prescripcion_id', $linea['prescripcion_id'])->exists(), 409, 'Esta prescripción ya fue cobrada. Actualiza el historial.');
                }
                if (isset($linea['servicio_id'])) {
                    $servicio = $servicios->get($linea['servicio_id']);
                    $esConsulta = $servicio && str_contains(strtoupper(Str::ascii($servicio->tipo_servicio)), 'CONSULTA');
                    if ($esConsulta) {
                        if (empty($linea['cita_id']) || (int) $linea['cantidad'] !== 1) {
                            throw ValidationException::withMessages(['detalles' => 'Selecciona una consulta agendada por cada servicio de consulta.']);
                        }
                        $cita = DB::table('citas')->where('id', $linea['cita_id'])->where('paciente_id', $pacienteId)
                            ->where('servicio_id', $servicio->id)->where('estado', 'por_confirmar')->first();
                        if (! $cita || $db->table('ventas_clinicas_ordenes')->where('cita_id', $linea['cita_id'])->exists()) {
                            throw ValidationException::withMessages(['detalles' => 'La consulta no esta pendiente, no corresponde al paciente o ya tiene una venta.']);
                        }
                    } elseif (! empty($linea['cita_id'])) {
                        throw ValidationException::withMessages(['detalles' => 'La cita solo puede asociarse a un servicio de consulta.']);
                    }
                    if (! $servicio || (! $esConsulta && ! $this->tipoEstudio($servicio)) || $linea['cantidad'] > 100) {
                        throw ValidationException::withMessages(['detalles' => 'Selecciona un servicio de imagenología activo y reconocido.']);
                    }
                    if (! in_array('Servicios', json_decode($caja->tipos_item, true) ?? [], true)) {
                        throw ValidationException::withMessages(['caja_id' => 'La caja seleccionada no permite vender servicios.']);
                    }
                    if ((int) round((float) $servicio->precio_venta * 100) !== (int) round((float) $linea['precio_unitario'] * 100)) {
                        throw ValidationException::withMessages(['detalles' => 'El precio del servicio cambió. Actualiza el catálogo.']);
                    }
                    $subtotal += (int) round((float) $servicio->precio_venta * 100) * $linea['cantidad'];

                    continue;
                }
                $item = $items->get($linea['item_id']);
                if (! $item) {
                    throw ValidationException::withMessages(['detalles' => 'Uno de los productos o insumos no está activo.']);
                }
                if ($item->precio_1 === null) {
                    throw ValidationException::withMessages(['detalles' => 'Registra el precio de venta de '.$item->nombre_comercial.' antes de venderlo.']);
                }
                if ($esPreventa && isset($linea['lote_id'])) {
                    $loteDisponible = $db->table('existencias_lote as e')->join('lotes_items as l', 'l.id', '=', 'e.lote_id')
                        ->where('e.almacen_id', $almacen->id)->where('l.item_id', $item->id)->where('l.id', $linea['lote_id'])->where('e.cantidad', '>', 0)
                        ->where(fn ($q) => $q->whereNull('l.vencimiento')->orWhereDate('l.vencimiento', '>=', now()->toDateString()))->exists();
                    if (! $loteDisponible) {
                        throw ValidationException::withMessages(['detalles' => 'El lote seleccionado no está disponible para '.$item->nombre_comercial.'.']);
                    }
                }
                $tipoPermitido = $item->tipo_base === 'INSUMO' ? 'Insumos' : 'Productos';
                if (! in_array($tipoPermitido, json_decode($caja->tipos_item, true) ?? [], true)) {
                    throw ValidationException::withMessages(['caja_id' => 'La caja seleccionada no permite vender '.mb_strtolower($tipoPermitido).'.']);
                }
                if (! in_array($tipoPermitido, json_decode($almacen->tipos_item, true) ?? [], true)) {
                    throw ValidationException::withMessages(['almacen_id' => 'El almacén seleccionado no permite vender '.mb_strtolower($tipoPermitido).'.']);
                }
                if ((int) round((float) $item->precio_1 * 100) !== (int) round((float) $linea['precio_unitario'] * 100)) {
                    throw ValidationException::withMessages(['detalles' => 'El precio de '.$item->nombre_comercial.' cambió. Actualiza el catálogo y el carrito.']);
                }
                $subtotal += (int) round((float) $item->precio_1 * 100) * $linea['cantidad'];
            }
            $descuento = (int) round((float) $datos['descuento'] * 100);
            if ($descuento > $subtotal) {
                throw ValidationException::withMessages(['descuento' => 'El descuento supera el total.']);
            }
            $pagado = collect($datos['pagos'])->sum(fn ($p) => (int) round((float) $p['monto'] * 100));
            if (! $esPreventa && ! $aCuenta && $pagado < $subtotal - $descuento) {
                throw ValidationException::withMessages(['pagos' => 'El pago no cubre el total.']);
            }
            $efectivo = collect($datos['pagos'])->where('metodo', 'Efectivo')->sum(fn ($p) => (int) round((float) $p['monto'] * 100));
            if ($pagado - ($subtotal - $descuento) > $efectivo) {
                throw ValidationException::withMessages(['pagos' => 'El cambio no puede superar el efectivo recibido.']);
            }
            $codigo = 'VTA-'.str_pad((string) ($db->table('carritos_venta')->where('usuario_sistema_id', $usuarioId)->count() + 1), 8, '0', STR_PAD_LEFT);
            while ($db->table('carritos_venta')->where('usuario_sistema_id', $usuarioId)->where('codigo', $codigo)->exists()) {
                $codigo = 'VTA-'.str_pad((string) ((int) substr($codigo, 4) + 1), 8, '0', STR_PAD_LEFT);
            }
            $ventaId = $preventa?->id ?? (string) Str::uuid();
            $codigo = $preventa && $preventa->usuario_sistema_id === $usuarioId ? $preventa->codigo : $codigo;
            $ahora = now();
            $cabecera = ['codigo' => $codigo, 'cliente_id' => $datos['cliente_id'], 'usuario_sistema_id' => $usuarioId, 'sucursal_id' => $caja->sucursal_id, 'caja_id' => $caja->id, 'estado' => $esPreventa ? 'BORRADOR' : ($aCuenta ? 'A_CUENTA' : 'COMPLETADA'), 'moneda' => 'BOB', 'subtotal' => $subtotal / 100, 'descuento' => $descuento / 100, 'total' => ($subtotal - $descuento) / 100, 'observaciones' => $preventa?->observaciones ?? match ($datos['origen'] ?? '') {
                'cocina' => 'Origen: cocina', 'farmacia' => 'Origen: farmacia', default => 'Origen: recepción clínica'
            }, 'cobrada_en' => ($aCuenta || $esPreventa) ? null : $ahora, 'updated_at' => $ahora];
            if ($preventa) {
                $db->table('carritos_venta')->where('id', $ventaId)->update($cabecera);
                $db->table('carrito_venta_detalles')->where('carrito_venta_id', $ventaId)->delete();
            } else {
                $db->table('carritos_venta')->insert([...$cabecera, 'id' => $ventaId, 'created_at' => $ahora]);
            }
            if ($aCuenta) {
                $db->table('cocina_cuentas')->insert([
                    'venta_id' => $ventaId, 'usuario_id' => $deudor->id,
                    'nombre_personal' => trim($deudor->nombres.' '.($deudor->apellidos ?? '')),
                    'monto' => ($subtotal - $descuento) / 100,
                    'saldo' => ($subtotal - $descuento) / 100,
                    'created_at' => $ahora, 'updated_at' => $ahora,
                ]);
            }
            foreach ($lineas as $linea) {
                if (isset($linea['prescripcion_id'])) {
                    $insertada = $db->table('cobros_prescripciones_consulta')->insertOrIgnore(['prescripcion_id' => $linea['prescripcion_id'], 'venta_id' => $ventaId, 'created_at' => $ahora, 'updated_at' => $ahora]);
                    abort_unless($insertada, 409, 'Esta prescripción ya fue cobrada. Actualiza el historial antes de continuar.');
                }
                if (isset($linea['servicio_id'])) {
                    $servicio = $servicios->get($linea['servicio_id']);
                    $detalleId = (string) Str::uuid();
                    $db->table('carrito_venta_detalles')->insert(['id' => $detalleId, 'carrito_venta_id' => $ventaId, 'codigo_item' => 'SRV-'.str_pad((string) $servicio->id, 6, '0', STR_PAD_LEFT), 'nombre_item' => $servicio->nombre, 'tipo_item' => 'Servicio', 'cantidad' => $linea['cantidad'], 'precio_unitario' => $servicio->precio_venta, 'descuento' => 0, 'total' => round((float) $servicio->precio_venta * $linea['cantidad'], 2), 'created_at' => $ahora, 'updated_at' => $ahora]);
                    $tipoOrden = ! empty($linea['cita_id']) ? 'CONSULTA' : $this->tipoEstudio($servicio);
                    for ($unidad = 1; ! $esPreventa && $unidad <= $linea['cantidad']; $unidad++) {
                        $db->table('ventas_clinicas_ordenes')->insert(['venta_detalle_id' => $detalleId, 'unidad' => $unidad, 'paciente_id' => $pacienteId, 'tipo' => $tipoOrden, 'cita_id' => $linea['cita_id'] ?? null, 'nombre' => $servicio->nombre, 'created_at' => $ahora, 'updated_at' => $ahora]);
                    }

                    continue;
                }
                $item = $items->get($linea['item_id']);
                $restante = $linea['cantidad'] * 1000;
                if (! $esPreventa) {
                    $existencias = $db->table('existencias_lote as e')->join('lotes_items as l', 'l.id', '=', 'e.lote_id')
                        ->where('e.almacen_id', $almacen->id)->where('l.item_id', $item->id)->where('e.cantidad', '>', 0)
                        ->when(isset($linea['lote_id']), fn ($q) => $q->where('l.id', $linea['lote_id']))
                        ->where(fn ($q) => $q->whereNull('l.vencimiento')->orWhereDate('l.vencimiento', '>=', now()->toDateString()))
                        ->orderByRaw('CASE WHEN l.vencimiento IS NULL THEN 1 ELSE 0 END')->orderBy('l.vencimiento')->orderBy('e.id')->lockForUpdate()->get(['e.id', 'e.lote_id', 'e.cantidad']);
                    foreach ($existencias as $existencia) {
                        $salida = min($restante, (int) round((float) $existencia->cantidad * 1000));
                        if ($salida <= 0) {
                            continue;
                        }
                        $db->table('existencias_lote')->where('id', $existencia->id)->decrement('cantidad', $salida / 1000);
                        $db->table('ventas_clinicas_salidas')->insert(['venta_id' => $ventaId, 'lote_id' => $existencia->lote_id, 'almacen_id' => $almacen->id, 'cantidad' => $salida / 1000, 'created_at' => $ahora, 'updated_at' => $ahora]);
                        $restante -= $salida;
                        if (! $restante) {
                            break;
                        }
                    }
                    if ($restante) {
                        throw ValidationException::withMessages(['detalles' => 'Stock insuficiente o vencido para '.$item->nombre_comercial.'.']);
                    }
                }
                $db->table('carrito_venta_detalles')->insert(['id' => (string) Str::uuid(), 'carrito_venta_id' => $ventaId, 'codigo_item' => 'ITM-'.str_pad((string) $item->id, 6, '0', STR_PAD_LEFT), 'nombre_item' => $item->nombre_comercial, 'tipo_item' => $item->tipo_base === 'INSUMO' ? 'Insumo' : 'Producto', 'cantidad' => $linea['cantidad'], 'precio_unitario' => $item->precio_1, 'descuento' => 0, 'total' => round((float) $item->precio_1 * $linea['cantidad'], 2), 'created_at' => $ahora, 'updated_at' => $ahora]);
            }
            if ($esPreventa) {
                $borrador = ['huella' => $huella, 'datos' => json_encode($datos, JSON_THROW_ON_ERROR), 'actualizado_por' => $usuarioId, 'updated_at' => $ahora];
                if ($registroPreventa) {
                    $db->table('preventas_clinicas')->where('id', $ventaId)->update([...$borrador, 'ultima_solicitud_id' => $datos['solicitud_id'], 'revision' => $registroPreventa->revision + 1]);
                } else {
                    $db->table('preventas_clinicas')->insert([...$borrador, 'id' => $ventaId, 'solicitud_id' => $datos['solicitud_id'], 'creado_por' => $usuarioId, 'created_at' => $ahora]);
                }
            } else {
                $db->table('ventas_clinicas_solicitudes')->insert(['solicitud_id' => $datos['solicitud_id'], 'usuario_id' => $usuarioId, 'venta_id' => $ventaId, 'huella' => $huella, 'pagos' => json_encode($datos['pagos'], JSON_THROW_ON_ERROR), 'cambio' => $aCuenta ? 0 : ($pagado - ($subtotal - $descuento)) / 100, 'created_at' => $ahora, 'updated_at' => $ahora]);
            }

            if (isset($datos['laboratorio'])) {
                abort_unless($pacienteId === $datos['laboratorio']['pacienteId'] && $servicios->every(fn (object $servicio): bool => $this->tipoEstudio($servicio) === 'LABORATORIO'), 422, 'Revisa el paciente y los servicios de laboratorio.');
                $this->registrarLaboratorio($datos, $ventaId, $usuarioId);
            }

            return $db->table('carritos_venta')->where('id', $ventaId)->first();
        }, 3));

        $pendiente = false;
        if (! $esPreventa && collect($datos['detalles'])->contains(fn ($linea) => isset($linea['servicio_id']))) {
            try {
                app(SincronizarOrdenVenta::class)->procesar($db, $venta->id);
            } catch (\Throwable $error) {
                report($error);
                $pendiente = true;
            }
        }

        return response()->json(['data' => $venta, 'ordenes_pendientes' => $pendiente], 201);
    }

    /** @param array<string, mixed> $datos */
    private function registrarLaboratorio(array $datos, string $ventaId, string $usuarioId): void
    {
        $paciente = DB::table('pacientes')->where('id', $datos['laboratorio']['pacienteId'])->first() ?? abort(422, 'Paciente no encontrado.');
        $operacion = app(OperacionLaboratorio::class);
        $tipos = collect($operacion->catalogo(true)['tipos']);
        $estudios = [];
        foreach ($datos['detalles'] as $linea) {
            $id = 'servicio-'.$linea['servicio_id'];
            $codigo = 'SRV-'.str_pad((string) $linea['servicio_id'], 6, '0', STR_PAD_LEFT);
            $tipo = $tipos->firstWhere('inventarioId', $id) ?? $tipos->first(fn (array $t): bool => empty($t['inventarioId']) && strtoupper($t['codigo']) === $codigo);
            abort_unless($tipo, 422, 'Configura el examen '.$codigo.' antes de cobrar.');
            $estudios[] = ['id' => $tipo['id'], 'nombre' => $tipo['nombre']];
        }
        $operacion->crear([...$datos['laboratorio'], 'id' => $datos['solicitud_id'], 'consultaId' => 'venta-'.$ventaId,
            'paciente' => trim($paciente->nombres.' '.$paciente->apellido_paterno.' '.$paciente->apellido_materno),
            'ci' => $paciente->ci, 'medico' => $datos['laboratorio']['medico'] ?? '', 'origen' => 'ambulatorio',
            'procedencia' => 'recepcion', 'estudios' => $estudios], $usuarioId);
    }

    private function tipoEstudio(object $servicio): ?string
    {
        $texto = strtoupper(Str::ascii(implode(' ', [$servicio->tipo_servicio ?? '', $servicio->categoria ?? '', $servicio->nombre])));

        return match (true) {
            in_array(strtoupper(Str::ascii(trim($servicio->tipo_servicio ?? ''))), ['LABORATORIO', 'LABORATORIOS'], true) => 'LABORATORIO',
            str_contains($texto, 'ECOCARDIO') => 'ECOCARDIOGRAMA',
            str_contains($texto, 'TOMOGRAF') => 'TOMOGRAFIA',
            str_contains($texto, 'ECOGRAF') => 'ECOGRAFIA',
            str_contains($texto, 'RADIOGRAF'), str_contains($texto, 'RAYOS X') => 'RADIOGRAFIA',
            default => null,
        };
    }

    public function recuperarOrdenes(Request $request, AccesoCompartido $acceso, SincronizarOrdenVenta $sincronizador): JsonResponse
    {
        $admin = $this->autorizar($request, $acceso);
        $db = $acceso->conexion();
        $ventas = $db->table('ventas_clinicas_ordenes as o')
            ->join('carrito_venta_detalles as d', 'd.id', '=', 'o.venta_detalle_id')
            ->join('carritos_venta as v', 'v.id', '=', 'd.carrito_venta_id')
            ->when(! $admin, fn ($query) => $query->where('v.usuario_sistema_id', $request->user()->id))->where('v.estado', 'COMPLETADA')
            ->whereNull('o.procesada_en')->distinct()->limit(25)->pluck('v.id');
        $errores = 0;
        foreach ($ventas as $ventaId) {
            try {
                $sincronizador->procesar($db, $ventaId);
            } catch (\Throwable $error) {
                report($error);
                $errores++;
            }
        }

        return response()->json(['ventas_revisadas' => $ventas->count(), 'pendientes' => $errores]);
    }

    public function consultarSolicitud(Request $request, string $solicitud, AccesoCompartido $acceso): JsonResponse
    {
        $this->autorizar($request, $acceso);
        $venta = $acceso->conexion()->table('ventas_clinicas_solicitudes as s')
            ->join('carritos_venta as v', 'v.id', '=', 's.venta_id')
            ->where('s.solicitud_id', $solicitud)->where('s.usuario_id', $request->user()->id)
            ->first(['v.id', 'v.codigo', 'v.estado']);
        abort_unless($venta, 404);

        return response()->json(['data' => $venta]);
    }
}
