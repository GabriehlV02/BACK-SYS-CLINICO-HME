<?php

namespace Tests\Feature;

use App\Flows\Atenciones\PrescripcionesConsulta;
use App\Flows\Autenticacion\AccesoCompartido;
use App\Http\Middleware\RegistrarAuditoriaAccion;
use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class VentaProductosRecepcionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
        $this->actingAs(new GenericUser(['id' => 'user']));
        $db = DB::connection();
        $tablas = [
            'usuarios_sistema (id text primary key, nombres text, apellidos text, usuario text, ci text, estado text, tipo_usuario text)',
            'roles (id text, activo boolean)',
            'rol_usuario (usuario_id text, rol_id text)',
            'rol_sistema (rol_id text, sistema_id text)',
            'sistemas (id text, codigo text, activo boolean)',
            'permiso_rol (rol_id text, permiso_id text)',
            'permisos (id text, sistema_id text, codigo text, activo boolean)',
            'sucursales_inventario (id integer primary key, nombre text, activo boolean)',
            'cajas (id integer primary key, nombre text, codigo text, sucursal_id integer, tipos_item text, activo boolean)',
            'almacenes_inventario (id integer primary key, nombre text, sucursal_id integer, tipos_item text, activo boolean)',
            'almacen_caja (caja_id integer, almacen_id integer)',
            'caja_usuario (caja_id integer, usuario_id text)',
            'sucursal_usuario (sucursal_id integer, usuario_id text)',
            'almacen_usuario (almacen_id integer, usuario_id text)',
            'clientes (id text primary key, nombre_razon_social text, nit_ci text, telefono text, correo text, activo boolean, created_at text, updated_at text)',
            'tipos_inventario (id integer primary key, tipo_base text, activo boolean)',
            'productos_base (id integer primary key, tipo_id integer, estado text)',
            'items_inventario (id integer primary key, producto_base_id integer, nombre_comercial text, precio_1 numeric, estado text)',
            'lotes_items (id integer primary key, item_id integer, vencimiento text)',
            'existencias_lote (id integer primary key, lote_id integer, almacen_id integer, cantidad numeric)',
            'carritos_venta (id text primary key, codigo text, cliente_id text, usuario_sistema_id text, sucursal_id integer, caja_id integer, estado text, moneda text, subtotal numeric, descuento numeric, total numeric, observaciones text, cobrada_en text, created_at text, updated_at text)',
            'carrito_venta_detalles (id text primary key, carrito_venta_id text, codigo_item text, nombre_item text, tipo_item text, cantidad numeric, precio_unitario numeric, descuento numeric, total numeric, created_at text, updated_at text)',
            'ventas_clinicas_solicitudes (solicitud_id text primary key, usuario_id text, venta_id text, huella text, pagos text, cambio numeric, created_at text, updated_at text)',
            'cobros_prescripciones_consulta (prescripcion_id text primary key, venta_id text, created_at text, updated_at text)',
            'preventas_clinicas (id text primary key, solicitud_id text unique, ultima_solicitud_id text unique, huella text, datos text, revision integer default 1, creado_por text, actualizado_por text, created_at text, updated_at text)',
            'ventas_clinicas_salidas (id integer primary key, venta_id text, lote_id integer, almacen_id integer, cantidad numeric, created_at text, updated_at text)',
            'cocina_cuentas (venta_id text primary key, usuario_id text, nombre_personal text, monto numeric, saldo numeric, created_at text, updated_at text)',
        ];
        foreach ($tablas as $tabla) {
            $db->statement('CREATE TABLE '.$tabla);
        }
        $db->table('usuarios_sistema')->insert(['id' => 'user']);
        $db->table('sucursales_inventario')->insert(['id' => 1, 'nombre' => 'Central', 'activo' => true]);
        $db->table('cajas')->insert(['id' => 1, 'nombre' => 'Caja', 'codigo' => 'CAJ', 'sucursal_id' => 1, 'tipos_item' => '["Productos"]', 'activo' => true]);
        $db->table('almacenes_inventario')->insert(['id' => 1, 'nombre' => 'Almacén', 'sucursal_id' => 1, 'tipos_item' => '["Productos","Insumos"]', 'activo' => true]);
        $db->table('almacen_caja')->insert(['caja_id' => 1, 'almacen_id' => 1]);
        $db->table('caja_usuario')->insert(['caja_id' => 1, 'usuario_id' => 'user']);
        $db->table('sucursal_usuario')->insert(['sucursal_id' => 1, 'usuario_id' => 'user']);
        $db->table('almacen_usuario')->insert(['almacen_id' => 1, 'usuario_id' => 'user']);
        $db->table('clientes')->insert(['id' => '11111111-1111-4111-8111-111111111111']);
        $db->table('tipos_inventario')->insert(['id' => 1, 'tipo_base' => 'PRODUCTO', 'activo' => true]);
        $db->table('productos_base')->insert(['id' => 1, 'tipo_id' => 1, 'estado' => 'ACTIVO']);
        $db->table('items_inventario')->insert(['id' => 1, 'producto_base_id' => 1, 'nombre_comercial' => 'Producto', 'precio_1' => 5, 'estado' => 'ACTIVO']);
        $db->table('lotes_items')->insert(['id' => 1, 'item_id' => 1, 'vencimiento' => null]);
        $db->table('existencias_lote')->insert(['id' => 1, 'lote_id' => 1, 'almacen_id' => 1, 'cantidad' => 3]);
        $mock = $this->mock(AccesoCompartido::class);
        $mock->shouldReceive('conexion')->andReturn($db);
        $mock->shouldReceive('esAdministrador')->andReturn(true);
    }

    private function datos(int $cantidad = 2): array
    {
        return ['solicitud_id' => '22222222-2222-4222-8222-222222222222', 'cliente_id' => '11111111-1111-4111-8111-111111111111', 'caja_id' => 1, 'almacen_id' => 1, 'descuento' => 0, 'detalles' => [['item_id' => 1, 'cantidad' => $cantidad, 'precio_unitario' => 5]], 'pagos' => [['metodo' => 'Efectivo', 'monto' => $cantidad * 5]]];
    }

    public function test_cobra_la_cantidad_recetada_y_rechaza_otro_paciente_o_articulo(): void
    {
        $db = DB::connection();
        $db->statement('ALTER TABLE clientes ADD COLUMN paciente_id text');
        $db->statement('CREATE TABLE citas (id integer primary key, paciente_id text, doctor text)');
        $db->table('citas')->insert(['id' => 1, 'paciente_id' => 'paciente-qa', 'doctor' => 'Medico QA']);
        $db->table('clientes')->update(['paciente_id' => 'paciente-qa']);
        (require database_path('migrations/2026_12_28_081537_create_prescripciones_consulta_tables.php'))->up();
        app(PrescripcionesConsulta::class)->registrar($db->table('citas')->first(), ['documentos' => ['ordenes' => [['tipo' => 'Medicamento', 'detalle' => 'Producto', 'itemId' => 'item-1', 'cantidad' => 2]]]]);
        $datos = $this->datos();
        $datos['detalles'][0]['prescripcion_id'] = $db->table('prescripciones_consulta')->value('id');
        $alterada = $datos;
        $alterada['detalles'][0]['cantidad'] = 1;
        $this->postJson('/api/v1/recepcion/ventas', $alterada)->assertUnprocessable();
        $db->table('clientes')->update(['paciente_id' => 'otro-paciente']);
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertUnprocessable();
        $this->assertDatabaseCount('carritos_venta', 0);
        $this->assertEquals(3, $db->table('existencias_lote')->value('cantidad'));
        $db->table('clientes')->update(['paciente_id' => 'paciente-qa']);
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertCreated();
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertCreated();
        $datos['solicitud_id'] = '33333333-3333-4333-8333-333333333333';
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertConflict();
        $this->assertDatabaseCount('carritos_venta', 1);
        $this->assertEquals(1, $db->table('existencias_lote')->value('cantidad'));
    }

    public function test_rechaza_vender_un_producto_con_precio_pendiente_sin_descontar_stock(): void
    {
        DB::table('items_inventario')->where('id', 1)->update(['precio_1' => null]);
        $datos = $this->datos();
        $datos['detalles'][0]['precio_unitario'] = 0;
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertUnprocessable()
            ->assertJsonValidationErrors('detalles');
        $this->assertDatabaseHas('existencias_lote', ['id' => 1, 'cantidad' => 3]);
        $this->assertDatabaseCount('carritos_venta', 0);
    }

    public function test_pago_mixto_guarda_ambos_metodos_y_una_sola_salida(): void
    {
        $datos = $this->datos();
        $datos['pagos'] = [['metodo' => 'Efectivo', 'monto' => 6], ['metodo' => 'QR', 'monto' => 4]];
        $id = $this->postJson('/api/v1/recepcion/ventas', $datos)->assertCreated()->json('data.id');
        $solicitud = DB::table('ventas_clinicas_solicitudes')->where('venta_id', $id)->first();
        $this->assertSame($datos['pagos'], json_decode($solicitud->pagos, true));
        $this->assertEquals(0, $solicitud->cambio);
        $this->assertDatabaseHas('carritos_venta', ['id' => $id, 'total' => 10, 'estado' => 'COMPLETADA']);
        $this->assertDatabaseCount('ventas_clinicas_salidas', 1);
        $this->assertEquals(1, DB::table('existencias_lote')->value('cantidad'));
    }

    public function test_vende_solo_el_lote_elegido_aunque_otro_venza_antes(): void
    {
        DB::table('lotes_items')->where('id', 1)->update(['vencimiento' => '2098-01-01']);
        DB::table('lotes_items')->insert(['id' => 2, 'item_id' => 1, 'vencimiento' => '2099-01-01']);
        DB::table('existencias_lote')->insert(['id' => 2, 'lote_id' => 2, 'almacen_id' => 1, 'cantidad' => 5]);
        $datos = $this->datos();
        $datos['detalles'][0]['lote_id'] = 2;

        $venta = $this->postJson('/api/v1/recepcion/ventas', $datos)->assertCreated()->json('data.id');

        $this->assertDatabaseHas('existencias_lote', ['id' => 1, 'cantidad' => 3]);
        $this->assertDatabaseHas('existencias_lote', ['id' => 2, 'cantidad' => 3]);
        $this->assertDatabaseHas('ventas_clinicas_salidas', ['venta_id' => $venta, 'lote_id' => 2, 'cantidad' => 2]);
        $this->assertDatabaseCount('ventas_clinicas_salidas', 1);
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertCreated()->assertJsonPath('data.id', $venta);
        $this->assertDatabaseHas('existencias_lote', ['id' => 2, 'cantidad' => 3]);
    }

    public function test_devuelve_422_si_el_lote_elegido_no_alcanza_sin_usar_otro_lote(): void
    {
        DB::table('lotes_items')->insert(['id' => 2, 'item_id' => 1, 'vencimiento' => null]);
        DB::table('existencias_lote')->insert(['id' => 2, 'lote_id' => 2, 'almacen_id' => 1, 'cantidad' => 1]);
        $datos = $this->datos();
        $datos['detalles'][0]['lote_id'] = 2;

        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertUnprocessable()->assertJsonValidationErrors('detalles');

        $this->assertDatabaseHas('existencias_lote', ['id' => 1, 'cantidad' => 3]);
        $this->assertDatabaseHas('existencias_lote', ['id' => 2, 'cantidad' => 1]);
        $this->assertDatabaseCount('carritos_venta', 0);
        $this->assertDatabaseCount('ventas_clinicas_salidas', 0);
    }

    public function test_devuelve_422_si_el_lote_es_de_otro_producto(): void
    {
        DB::table('lotes_items')->insert(['id' => 2, 'item_id' => 99, 'vencimiento' => null]);
        DB::table('existencias_lote')->insert(['id' => 2, 'lote_id' => 2, 'almacen_id' => 1, 'cantidad' => 10]);
        $datos = $this->datos();
        $datos['detalles'][0]['lote_id'] = 2;

        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertUnprocessable()->assertJsonValidationErrors('detalles');

        $this->assertDatabaseHas('existencias_lote', ['id' => 2, 'cantidad' => 10]);
        $this->assertDatabaseCount('carritos_venta', 0);
    }

    public function test_devuelve_422_si_el_lote_es_de_otro_almacen(): void
    {
        DB::table('lotes_items')->insert(['id' => 2, 'item_id' => 1, 'vencimiento' => null]);
        DB::table('existencias_lote')->insert(['id' => 2, 'lote_id' => 2, 'almacen_id' => 99, 'cantidad' => 10]);
        $datos = $this->datos();
        $datos['detalles'][0]['lote_id'] = 2;

        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertUnprocessable()->assertJsonValidationErrors('detalles');

        $this->assertDatabaseHas('existencias_lote', ['id' => 2, 'cantidad' => 10]);
        $this->assertDatabaseCount('ventas_clinicas_salidas', 0);
    }

    public function test_devuelve_422_si_el_lote_elegido_esta_vencido(): void
    {
        DB::table('lotes_items')->insert(['id' => 2, 'item_id' => 1, 'vencimiento' => '2000-01-01']);
        DB::table('existencias_lote')->insert(['id' => 2, 'lote_id' => 2, 'almacen_id' => 1, 'cantidad' => 10]);
        $datos = $this->datos();
        $datos['detalles'][0]['lote_id'] = 2;

        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertUnprocessable()->assertJsonValidationErrors('detalles');

        $this->assertDatabaseHas('existencias_lote', ['id' => 2, 'cantidad' => 10]);
        $this->assertDatabaseCount('carritos_venta', 0);
    }

    public function test_devuelve_422_si_un_servicio_incluye_un_lote(): void
    {
        $datos = $this->datos();
        $datos['detalles'] = [['servicio_id' => 1, 'lote_id' => 1, 'cantidad' => 1, 'precio_unitario' => 5]];

        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertUnprocessable()->assertJsonValidationErrors('detalles');

        $this->assertDatabaseCount('carritos_venta', 0);
    }

    public function test_preventa_devuelve_422_si_el_lote_seleccionado_no_esta_disponible(): void
    {
        $datos = [...$this->datos(), 'pagos' => []];
        $datos['detalles'][0]['lote_id'] = 999;

        $this->postJson('/api/v1/recepcion/preventas', $datos)->assertUnprocessable()->assertJsonValidationErrors('detalles');

        $this->assertDatabaseCount('preventas_clinicas', 0);
        $this->assertDatabaseHas('existencias_lote', ['id' => 1, 'cantidad' => 3]);
    }

    public function test_reporte_filtra_por_usuario_y_fecha_incluso_para_administradores(): void
    {
        foreach ([
            ['propia', 'user', '2026-12-10 23:59:59', 'COMPLETADA', 40],
            ['ajena', 'otro', '2026-12-10 10:00:00', 'COMPLETADA', 80],
            ['posterior', 'user', '2026-12-11 00:00:00', 'COMPLETADA', 90],
            ['borrador', 'user', '2026-12-10 11:00:00', 'BORRADOR', 100],
        ] as [$id, $usuario, $fecha, $estado, $total]) {
            DB::table('carritos_venta')->insert([
                'id' => $id, 'codigo' => $id, 'usuario_sistema_id' => $usuario,
                'cobrada_en' => $fecha, 'estado' => $estado, 'total' => $total,
            ]);
        }
        $url = '/api/v1/recepcion/reportes/ventas-propias';
        $this->getJson($url.'?fecha_desde=2026-12-10&fecha_hasta=2026-12-10&usuario_id=otro')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', 'propia')->assertJsonPath('total', 1)
            ->assertJsonPath('monto', 40);
        $this->getJson($url.'?fecha_hasta=2026-12-10')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($url.'?fecha_desde=2026-12-11&fecha_hasta=2026-12-10')->assertUnprocessable();
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', 'posterior');
    }

    public function test_rechaza_pagos_negativos_insuficientes_y_cambio_sin_efectivo(): void
    {
        foreach ([['metodo' => 'Efectivo', 'monto' => -1], ['metodo' => 'Efectivo', 'monto' => 9], ['metodo' => 'QR', 'monto' => 11]] as $pago) {
            $this->postJson('/api/v1/recepcion/ventas', [...$this->datos(), 'pagos' => [$pago]])->assertUnprocessable();
        }
        $this->assertDatabaseCount('carritos_venta', 0);
        $this->assertDatabaseCount('ventas_clinicas_salidas', 0);
        $this->assertEquals(3, DB::table('existencias_lote')->value('cantidad'));
    }

    public function test_no_vende_un_lote_vencido_y_usa_el_lote_vigente(): void
    {
        $this->freezeTime();
        DB::table('lotes_items')->where('id', 1)->update(['vencimiento' => now()->subDay()->toDateString()]);
        $this->postJson('/api/v1/recepcion/ventas', $this->datos())->assertUnprocessable();
        $this->assertDatabaseCount('carritos_venta', 0);
        DB::table('lotes_items')->insert(['id' => 2, 'item_id' => 1, 'vencimiento' => now()->addMonth()->toDateString()]);
        DB::table('existencias_lote')->insert(['id' => 2, 'lote_id' => 2, 'almacen_id' => 1, 'cantidad' => 2]);
        $this->postJson('/api/v1/recepcion/ventas', $this->datos())->assertCreated();
        $this->assertDatabaseHas('existencias_lote', ['id' => 1, 'cantidad' => 3]);
        $this->assertDatabaseHas('existencias_lote', ['id' => 2, 'cantidad' => 0]);
        $this->assertDatabaseHas('ventas_clinicas_salidas', ['lote_id' => 2, 'cantidad' => 2]);
    }

    public function test_no_toma_stock_de_otro_almacen(): void
    {
        DB::table('existencias_lote')->where('id', 1)->update(['almacen_id' => 2]);
        $this->postJson('/api/v1/recepcion/ventas', $this->datos())->assertUnprocessable();
        $this->assertDatabaseCount('carritos_venta', 0);
        $this->assertEquals(3, DB::table('existencias_lote')->value('cantidad'));
    }

    private function habilitarReporteFarmacia(): void
    {
        DB::table('roles')->insert(['id' => 'qa', 'activo' => true]);
        DB::table('rol_usuario')->insert(['usuario_id' => 'user', 'rol_id' => 'qa']);
        DB::table('sistemas')->insert(['id' => 'conta', 'codigo' => 'CONTABLE', 'activo' => true]);
        DB::table('rol_sistema')->insert(['rol_id' => 'qa', 'sistema_id' => 'conta']);
        DB::table('permisos')->insert(['id' => 'ver', 'sistema_id' => 'conta', 'codigo' => 'VENTAS_VER', 'activo' => true]);
        DB::table('permiso_rol')->insert(['rol_id' => 'qa', 'permiso_id' => 'ver']);
    }

    public function test_venta_de_farmacia_aparece_en_su_reporte_y_no_mezcla_recepcion(): void
    {
        $this->habilitarReporteFarmacia();
        $datos = [...$this->datos(1), 'origen' => 'farmacia'];
        $id = $this->postJson('/api/v1/recepcion/ventas', $datos)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/recepcion/ventas', [...$this->datos(1), 'solicitud_id' => '33333333-3333-4333-8333-333333333333'])->assertCreated();
        $this->getJson('/api/v1/farmacia/reportes/ventas?fecha_desde='.now()->toDateString().'&fecha_hasta='.now()->toDateString())
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
    }

    public function test_recupera_en_el_reporte_ventas_antiguas_de_la_caja_de_farmacia(): void
    {
        $this->habilitarReporteFarmacia();
        DB::table('cajas')->where('id', 1)->update(['nombre' => 'CAJA DE FARMACIA']);
        $id = $this->postJson('/api/v1/recepcion/ventas', $this->datos())->assertCreated()->json('data.id');
        $this->getJson('/api/v1/farmacia/reportes/ventas?fecha_desde='.now()->toDateString().'&fecha_hasta='.now()->toDateString())
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
    }

    public function test_preventa_es_compartida_y_no_cobra_ni_descuenta_hasta_completarla(): void
    {
        $datos = [...$this->datos(), 'origen' => 'farmacia', 'pagos' => []];
        $datos['detalles'][0]['lote_id'] = 1;
        $id = $this->postJson('/api/v1/recepcion/preventas', $datos)->assertCreated()->assertJsonPath('data.estado', 'BORRADOR')->json('data.id');
        $this->postJson('/api/v1/recepcion/preventas', $datos)->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('carritos_venta', 1);
        $this->assertDatabaseCount('ventas_clinicas_solicitudes', 0);
        $this->assertDatabaseCount('ventas_clinicas_salidas', 0);
        $this->assertEquals(3, DB::table('existencias_lote')->value('cantidad'));
        $this->getJson('/api/v1/recepcion/preventas/'.$id)->assertOk()->assertJsonPath('data.revision', 1)->assertJsonPath('data.detalles.0.cantidad', 2)->assertJsonPath('data.detalles.0.lote_id', 1);
        $this->getJson('/api/v1/recepcion/clientes/'.$datos['cliente_id'].'/ventas')->assertOk()->assertJsonPath('data.0.estado', 'BORRADOR');
        $cobro = [...$this->datos(), 'origen' => 'farmacia', 'solicitud_id' => '33333333-3333-4333-8333-333333333333', 'preventa_id' => $id, 'preventa_revision' => 1];
        $this->postJson('/api/v1/recepcion/ventas', $cobro)->assertCreated()->assertJsonPath('data.id', $id)->assertJsonPath('data.estado', 'COMPLETADA');
        $this->postJson('/api/v1/recepcion/ventas', $cobro)->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('carritos_venta', 1);
        $this->assertDatabaseCount('carrito_venta_detalles', 1);
        $this->assertDatabaseCount('ventas_clinicas_solicitudes', 1);
        $this->assertEquals(1, DB::table('existencias_lote')->value('cantidad'));
        $this->getJson('/api/v1/recepcion/preventas/'.$id)->assertConflict();
        $this->postJson('/api/v1/recepcion/ventas', [...$cobro, 'solicitud_id' => '44444444-4444-4444-8444-444444444444'])->assertConflict();
    }

    public function test_preventa_rechaza_ediciones_antiguas_y_revalida_el_stock_al_cobrar(): void
    {
        $datos = [...$this->datos(), 'pagos' => []];
        $id = $this->postJson('/api/v1/recepcion/preventas', $datos)->assertCreated()->json('data.id');
        $edicion = [...$datos, 'solicitud_id' => '33333333-3333-4333-8333-333333333333', 'preventa_id' => $id, 'preventa_revision' => 1];
        $this->postJson('/api/v1/recepcion/preventas', $edicion)->assertCreated();
        $this->postJson('/api/v1/recepcion/preventas', $edicion)->assertCreated();
        $this->postJson('/api/v1/recepcion/preventas', [...$edicion, 'solicitud_id' => '44444444-4444-4444-8444-444444444444'])->assertConflict();
        $this->getJson('/api/v1/recepcion/preventas/'.$id)->assertJsonPath('data.revision', 2);
        DB::table('existencias_lote')->update(['cantidad' => 0]);
        $cobro = [...$this->datos(), 'solicitud_id' => '55555555-5555-4555-8555-555555555555', 'preventa_id' => $id, 'preventa_revision' => 2];
        $this->postJson('/api/v1/recepcion/ventas', $cobro)->assertUnprocessable();
        $this->assertDatabaseHas('carritos_venta', ['id' => $id, 'estado' => 'BORRADOR']);
        $this->assertDatabaseCount('ventas_clinicas_salidas', 0);
        $this->postJson('/api/v1/recepcion/preventas', [...$datos, 'solicitud_id' => '66666666-6666-4666-8666-666666666666', 'pagos' => [['metodo' => 'Efectivo', 'monto' => 10]]])->assertUnprocessable();
    }

    public function test_no_se_puede_cargar_una_preventa_sin_acceso_a_su_caja(): void
    {
        $id = $this->postJson('/api/v1/recepcion/preventas', [...$this->datos(), 'pagos' => []])->assertCreated()->json('data.id');
        DB::table('cajas')->where('id', 1)->update(['activo' => false]);
        $this->getJson('/api/v1/recepcion/preventas/'.$id)->assertForbidden();
    }

    public function test_venta_descuenta_stock_y_reintento_no_duplica(): void
    {
        $url = '/api/v1/recepcion/ventas';
        $id = $this->postJson($url, $this->datos())->assertCreated()->json('data.id');
        $this->postJson($url, $this->datos())->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertSame(1, DB::table('carritos_venta')->count());
        $this->assertEquals(1, DB::table('existencias_lote')->value('cantidad'));
        $this->assertSame(1, DB::table('ventas_clinicas_salidas')->count());
    }

    public function test_stock_insuficiente_revierte_la_venta(): void
    {
        $this->postJson('/api/v1/recepcion/ventas', $this->datos(4))->assertUnprocessable();
        $this->assertSame(0, DB::table('carritos_venta')->count());
        $this->assertEquals(3, DB::table('existencias_lote')->value('cantidad'));
    }

    public function test_cocina_cobra_sin_paciente_y_reintento_no_duplica(): void
    {
        $datos = $this->datos();
        unset($datos['cliente_id']);
        $datos['origen'] = 'cocina';

        $id = $this->postJson('/api/v1/recepcion/ventas', $datos)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertCreated()->assertJsonPath('data.id', $id);

        $cliente = DB::table('clientes')->where('nombre_razon_social', 'Público general - Cocina')->sole();
        $this->assertDatabaseHas('carritos_venta', ['id' => $id, 'cliente_id' => $cliente->id]);
        $this->assertDatabaseCount('carritos_venta', 1);
        $this->assertEquals(1, DB::table('existencias_lote')->value('cantidad'));
    }

    public function test_recepcion_sigue_exigiendo_cliente(): void
    {
        $datos = $this->datos();
        unset($datos['cliente_id']);

        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertUnprocessable()->assertJsonValidationErrors('cliente_id');
        $this->assertDatabaseCount('carritos_venta', 0);
    }

    public function test_cocina_rechaza_servicios_sin_paciente(): void
    {
        $datos = $this->datos();
        unset($datos['cliente_id'], $datos['detalles'][0]['item_id']);
        $datos['origen'] = 'cocina';
        $datos['detalles'][0]['servicio_id'] = 1;

        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertUnprocessable()->assertJsonValidationErrors('detalles');
        $this->assertDatabaseCount('carritos_venta', 0);
        $this->assertDatabaseCount('clientes', 1);
    }

    private function datosCuentaCocina(): array
    {
        DB::table('usuarios_sistema')->insert([
            'id' => '44444444-4444-4444-8444-444444444444', 'nombres' => 'Ana', 'apellidos' => 'Perez',
            'usuario' => 'ana', 'ci' => '12345', 'estado' => 'ACTIVO', 'tipo_usuario' => 'EMPRESA',
        ]);
        $datos = $this->datos();
        unset($datos['cliente_id']);

        return [...$datos, 'origen' => 'cocina', 'a_cuenta' => true, 'usuario_deudor_id' => '44444444-4444-4444-8444-444444444444', 'pagos' => []];
    }

    public function test_cocina_a_cuenta_guarda_deuda_y_descuenta_stock_sin_marcar_pago(): void
    {
        $datos = $this->datosCuentaCocina();
        $id = $this->postJson('/api/v1/recepcion/ventas', $datos)->assertCreated()->assertJsonPath('data.estado', 'A_CUENTA')->json('data.id');
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertCreated()->assertJsonPath('data.id', $id);

        $this->assertDatabaseHas('cocina_cuentas', ['venta_id' => $id, 'usuario_id' => $datos['usuario_deudor_id'], 'nombre_personal' => 'Ana Perez', 'monto' => 10, 'saldo' => 10]);
        $this->assertDatabaseHas('carritos_venta', ['id' => $id, 'estado' => 'A_CUENTA', 'cobrada_en' => null]);
        $this->assertDatabaseHas('ventas_clinicas_solicitudes', ['venta_id' => $id, 'pagos' => '[]', 'cambio' => 0]);
        $this->assertDatabaseCount('cocina_cuentas', 1);
        $this->assertDatabaseCount('carritos_venta', 1);
        $this->assertEquals(1, DB::table('existencias_lote')->value('cantidad'));
        $this->getJson('/api/v1/cocina/cuentas')->assertOk()->assertJsonPath('data.0.usuario_id', $datos['usuario_deudor_id'])->assertJsonCount(1, 'data');
    }

    public function test_cuenta_cocina_requiere_personal_y_no_permite_pagos(): void
    {
        $datos = $this->datosCuentaCocina();
        unset($datos['usuario_deudor_id']);
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertUnprocessable()->assertJsonValidationErrors('usuario_deudor_id');

        $datos['usuario_deudor_id'] = '44444444-4444-4444-8444-444444444444';
        $datos['pagos'] = [['metodo' => 'Efectivo', 'monto' => 10]];
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertUnprocessable()->assertJsonValidationErrors('pagos');
        $this->assertDatabaseCount('cocina_cuentas', 0);
        $this->assertDatabaseCount('carritos_venta', 0);
    }

    public function test_no_admite_deuda_a_usuario_inactivo_o_paciente(): void
    {
        $datos = $this->datosCuentaCocina();
        foreach ([['estado' => 'INACTIVO', 'tipo_usuario' => 'EMPRESA'], ['estado' => 'ACTIVO', 'tipo_usuario' => 'PACIENTE']] as $estado) {
            DB::table('usuarios_sistema')->where('id', $datos['usuario_deudor_id'])->update($estado);
            $this->postJson('/api/v1/recepcion/ventas', $datos)->assertUnprocessable()->assertJsonValidationErrors('usuario_deudor_id');
        }
        $this->assertDatabaseCount('cocina_cuentas', 0);
        $this->assertDatabaseCount('carritos_venta', 0);
        $this->assertEquals(3, DB::table('existencias_lote')->value('cantidad'));
    }

    public function test_venta_fuera_de_cocina_no_puede_quedar_a_cuenta(): void
    {
        $datos = $this->datosCuentaCocina();
        unset($datos['origen']);
        $datos['cliente_id'] = $this->datos()['cliente_id'];
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertUnprocessable()->assertJsonValidationErrors('a_cuenta');
        $this->assertDatabaseCount('carritos_venta', 0);
    }

    public function test_venta_pagada_sin_pago_se_rechaza(): void
    {
        $datos = $this->datos();
        $datos['pagos'] = [];
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertUnprocessable()->assertJsonValidationErrors('pagos');
        $this->assertDatabaseCount('carritos_venta', 0);
    }

    public function test_busqueda_cocina_devuelve_solo_personal_activo_y_campos_publicos(): void
    {
        $datos = $this->datosCuentaCocina();
        $this->getJson('/api/v1/cocina/personal?buscar=ana')->assertOk()->assertExactJson(['data' => [[
            'id' => $datos['usuario_deudor_id'], 'nombres' => 'Ana', 'apellidos' => 'Perez', 'usuario' => 'ana', 'ci' => '12345',
        ]]]);
        DB::table('usuarios_sistema')->where('id', $datos['usuario_deudor_id'])->update(['estado' => 'INACTIVO']);
        $this->getJson('/api/v1/cocina/personal?buscar=ana')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_personal_y_cuentas_cocina_requieren_permiso_de_ventas(): void
    {
        $acceso = \Mockery::mock(AccesoCompartido::class);
        $acceso->shouldReceive('conexion')->andReturn(DB::connection());
        $acceso->shouldReceive('esAdministrador')->andReturn(false);
        $this->app->instance(AccesoCompartido::class, $acceso);
        $this->getJson('/api/v1/cocina/personal?buscar=ana')->assertForbidden();
        $this->getJson('/api/v1/cocina/cuentas')->assertForbidden();
    }

    public function test_rechaza_un_precio_desactualizado(): void
    {
        $datos = $this->datos();
        $datos['detalles'][0]['precio_unitario'] = 4;
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertUnprocessable();
        $this->assertSame(0, DB::table('carritos_venta')->count());
    }

    public function test_usuario_sin_permiso_no_puede_vender(): void
    {
        $acceso = \Mockery::mock(AccesoCompartido::class);
        $acceso->shouldReceive('conexion')->andReturn(DB::connection());
        $acceso->shouldReceive('esAdministrador')->andReturn(false);
        $this->app->instance(AccesoCompartido::class, $acceso);
        $this->postJson('/api/v1/recepcion/ventas', $this->datos())->assertForbidden();
        $this->assertSame(0, DB::table('carritos_venta')->count());
    }

    public function test_historial_muestra_solo_ventas_del_cliente_y_sus_detalles(): void
    {
        $this->postJson('/api/v1/recepcion/ventas', $this->datos())->assertCreated();
        $otroCliente = '33333333-3333-4333-8333-333333333333';
        DB::table('clientes')->insert(['id' => $otroCliente]);
        $this->getJson('/api/v1/recepcion/clientes/'.$otroCliente.'/ventas')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/recepcion/clientes/'.$this->datos()['cliente_id'].'/ventas')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.detalles.0.nombre_item', 'Producto')
            ->assertJsonPath('data.0.pagos.0.metodo', 'Efectivo');
    }

    public function test_historial_requiere_permiso_de_ventas(): void
    {
        $acceso = \Mockery::mock(AccesoCompartido::class);
        $acceso->shouldReceive('conexion')->andReturn(DB::connection());
        $acceso->shouldReceive('esAdministrador')->andReturn(false);
        $this->app->instance(AccesoCompartido::class, $acceso);
        $this->getJson('/api/v1/recepcion/clientes/'.$this->datos()['cliente_id'].'/ventas')->assertForbidden();
    }

    private function agregarInsumo(): void
    {
        DB::table('tipos_inventario')->insert(['id' => 2, 'tipo_base' => 'INSUMO', 'activo' => true]);
        DB::table('productos_base')->insert(['id' => 2, 'tipo_id' => 2, 'estado' => 'ACTIVO']);
        DB::table('items_inventario')->insert(['id' => 2, 'producto_base_id' => 2, 'nombre_comercial' => 'Guantes', 'precio_1' => 3, 'estado' => 'ACTIVO']);
        DB::table('lotes_items')->insert(['id' => 2, 'item_id' => 2, 'vencimiento' => null]);
        DB::table('existencias_lote')->insert(['id' => 2, 'lote_id' => 2, 'almacen_id' => 1, 'cantidad' => 5]);
    }

    public function test_venta_mixta_registra_insumo_y_descuenta_su_lote(): void
    {
        $this->agregarInsumo();
        DB::table('cajas')->where('id', 1)->update(['tipos_item' => '["Productos","Insumos"]']);
        $datos = $this->datos();
        $datos['detalles'][] = ['item_id' => 2, 'cantidad' => 2, 'precio_unitario' => 3];
        $datos['pagos'][0]['monto'] = 16;
        $url = '/api/v1/recepcion/ventas';
        $id = $this->postJson($url, $datos)->assertCreated()->json('data.id');
        $this->postJson($url, $datos)->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertSame(1, DB::table('carritos_venta')->count());
        $this->assertEquals(3, DB::table('existencias_lote')->where('id', 2)->value('cantidad'));
        $this->assertDatabaseHas('carrito_venta_detalles', ['carrito_venta_id' => $id, 'nombre_item' => 'Guantes', 'tipo_item' => 'Insumo']);
        $this->assertDatabaseHas('ventas_clinicas_salidas', ['venta_id' => $id, 'lote_id' => 2, 'almacen_id' => 1, 'cantidad' => 2]);
    }

    public function test_rechaza_insumos_no_permitidos_por_caja_o_almacen(): void
    {
        $this->agregarInsumo();
        $datos = $this->datos();
        $datos['detalles'] = [['item_id' => 2, 'cantidad' => 2, 'precio_unitario' => 3]];
        $datos['pagos'][0]['monto'] = 6;
        $url = '/api/v1/recepcion/ventas';
        $this->postJson($url, $datos)->assertUnprocessable()->assertJsonValidationErrors('caja_id');
        DB::table('cajas')->where('id', 1)->update(['tipos_item' => '["Insumos"]']);
        DB::table('almacenes_inventario')->where('id', 1)->update(['tipos_item' => '["Productos"]']);
        $this->postJson($url, $datos)->assertUnprocessable()->assertJsonValidationErrors('almacen_id');
        $this->assertSame(0, DB::table('carritos_venta')->count());
        $this->assertEquals(5, DB::table('existencias_lote')->where('id', 2)->value('cantidad'));
    }

    public function test_stock_insuficiente_de_insumo_revierte_venta_mixta(): void
    {
        $this->agregarInsumo();
        DB::table('cajas')->where('id', 1)->update(['tipos_item' => '["Productos","Insumos"]']);
        $datos = $this->datos();
        $datos['detalles'][] = ['item_id' => 2, 'cantidad' => 6, 'precio_unitario' => 3];
        $datos['pagos'][0]['monto'] = 28;
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertUnprocessable()->assertJsonValidationErrors('detalles');
        $this->assertSame(0, DB::table('carritos_venta')->count());
        $this->assertEquals(3, DB::table('existencias_lote')->where('id', 1)->value('cantidad'));
        $this->assertEquals(5, DB::table('existencias_lote')->where('id', 2)->value('cantidad'));
    }

    private function prepararCobroEstudio(): array
    {
        $db = DB::connection();
        $db->statement('ALTER TABLE clientes ADD COLUMN paciente_id text');
        $db->statement('ALTER TABLE tipos_inventario ADD COLUMN nombre text');
        $db->statement('CREATE TABLE pacientes (id text primary key)');
        $db->statement('CREATE TABLE categorias_inventario (id integer primary key, nombre text)');
        $db->statement('CREATE TABLE servicios (id integer primary key, nombre text, precio_venta numeric, tipo_id integer, categoria_id integer, estado text)');
        $db->statement('CREATE TABLE ventas_clinicas_ordenes (id integer primary key autoincrement, venta_detalle_id text, unidad integer, paciente_id text, tipo text, cita_id integer unique, nombre text, procesada_en text, created_at text, updated_at text)');
        $db->statement('CREATE TABLE estudios (id text primary key, paciente_id text, codigo text unique, tipo text, nombre text, estado text, estado_detalle text, solicitado_por text, solicitado_en text, venta_detalle_id text, venta_detalle_unidad integer, created_at text, updated_at text, unique (venta_detalle_id, venta_detalle_unidad))');
        $db->statement('CREATE TABLE estudios_radiografia (id text primary key, estudio_id text unique, created_at text, updated_at text)');
        $paciente = '33333333-3333-4333-8333-333333333333';
        $db->table('pacientes')->insert(['id' => $paciente]);
        $db->table('clientes')->where('id', $this->datos()['cliente_id'])->update(['paciente_id' => $paciente]);
        $db->table('tipos_inventario')->insert(['id' => 2, 'nombre' => 'Imagenología', 'tipo_base' => 'SERVICIO', 'activo' => true]);
        $db->table('servicios')->insert(['id' => 2, 'nombre' => 'Radiografía de tórax AP', 'precio_venta' => 120, 'tipo_id' => 2, 'estado' => 'ACTIVO']);
        $db->table('cajas')->where('id', 1)->update(['tipos_item' => '["Productos","Servicios"]']);
        $datos = $this->datos();
        $datos['detalles'] = [['servicio_id' => 2, 'cantidad' => 1, 'precio_unitario' => 120]];
        unset($datos['caja_id'], $datos['almacen_id']);
        $datos['usar_asignacion_usuario'] = true;
        $datos['pagos'] = [['metodo' => 'Efectivo', 'monto' => 60], ['metodo' => 'QR', 'monto' => 60]];

        return [$db, $datos, $paciente];
    }

    public function test_laboratorio_valida_antes_de_cobrar_y_no_duplica_la_orden(): void
    {
        [$db, $datos, $paciente] = $this->prepararCobroEstudio();
        (require database_path('migrations/2026_12_23_145215_create_laboratorio_operacion_tables.php'))->up();
        $db->statement('CREATE TABLE estudios_laboratorio (id text primary key, estudio_id text unique, created_at text, updated_at text)');
        foreach (['ci', 'nombres', 'apellido_paterno', 'apellido_materno'] as $campo) {
            $db->statement("ALTER TABLE pacientes ADD COLUMN $campo text");
        }
        $db->table('pacientes')->update(['ci' => 'QA123', 'nombres' => 'Paciente QA']);
        $db->table('tipos_inventario')->where('id', 2)->update(['nombre' => 'LABORATORIO']);
        $db->table('servicios')->update(['nombre' => 'Hemograma']);
        $datos['laboratorio'] = ['pacienteId' => $paciente, 'prioridad' => 'urgente'];
        $url = '/api/v1/recepcion/ventas';
        $this->postJson($url, $datos)->assertUnprocessable();
        $this->assertDatabaseCount('carritos_venta', 0);
        $db->table('laboratorio_configuracion')->update(['contenido' => json_encode(['categorias' => [], 'tipos' => [[
            'id' => 'hemograma', 'nombre' => 'Hemograma', 'activo' => true, 'inventarioId' => 'servicio-2', 'categoriaId' => '',
            'parametros' => [['id' => 'qa', 'nombre' => 'QA', 'tipo' => 'numero']],
        ]]], JSON_THROW_ON_ERROR)]);
        $id = $this->postJson($url, $datos)->assertCreated()->json('data.id');
        $this->postJson($url, $datos)->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('carritos_venta', 1);
        $this->assertDatabaseCount('laboratorio_solicitudes', 1);
        $this->assertDatabaseHas('laboratorio_solicitudes', ['id' => $datos['solicitud_id'], 'consulta_id' => 'venta-'.$id]);
    }

    public function test_cobro_de_imagenologia_crea_orden_y_el_reintento_no_duplica(): void
    {
        [$db, $datos, $paciente] = $this->prepararCobroEstudio();
        $this->getJson('/api/v1/recepcion/ventas/opciones')->assertOk()->assertJsonPath('asignacion_usuario.caja_id', 1)->assertJsonPath('asignacion_usuario.almacen_id', 1);
        $id = $this->postJson('/api/v1/recepcion/ventas', $datos)->assertCreated()->assertJsonPath('ordenes_pendientes', false)->json('data.id');
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertCreated()->assertJsonPath('data.id', $id)->assertJsonPath('ordenes_pendientes', false);
        $this->getJson('/api/v1/recepcion/ventas/solicitud/'.$datos['solicitud_id'])->assertOk()->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('carritos_venta', 1);
        $this->assertDatabaseCount('estudios', 1);
        $this->assertDatabaseHas('estudios', ['paciente_id' => $paciente, 'tipo' => 'RADIOGRAFIA', 'nombre' => 'Radiografía de tórax AP']);
        $this->assertDatabaseCount('estudios_radiografia', 1);
        $db->table('ventas_clinicas_ordenes')->update(['procesada_en' => null]);
        $this->postJson('/api/v1/recepcion/ordenes/recuperar')->assertOk()->assertJsonPath('ventas_revisadas', 1)->assertJsonPath('pendientes', 0);
        $this->assertDatabaseCount('estudios', 1);
        $db->statement('DROP TABLE estudios_radiografia');
        $datos['solicitud_id'] = '44444444-4444-4444-8444-444444444444';
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertCreated()->assertJsonPath('ordenes_pendientes', true);
        $this->assertDatabaseCount('carritos_venta', 2);
        $this->assertDatabaseCount('estudios', 1);
        $db->statement('CREATE TABLE estudios_radiografia (id text primary key, estudio_id text unique, created_at text, updated_at text)');
        $this->postJson('/api/v1/recepcion/ordenes/recuperar')->assertOk()->assertJsonPath('pendientes', 0);
        $this->assertDatabaseCount('estudios', 2);
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertCreated()->assertJsonPath('ordenes_pendientes', false);
        $this->assertDatabaseCount('carritos_venta', 2);
    }

    public function test_cobro_de_laboratorio_crea_estudio_pagado_y_reintenta_sin_duplicar(): void
    {
        $db = DB::connection();
        $db->statement('ALTER TABLE clientes ADD COLUMN paciente_id text');
        $db->statement('ALTER TABLE tipos_inventario ADD COLUMN nombre text');
        $db->statement('CREATE TABLE pacientes (id text primary key, nombres text, apellido_paterno text, apellido_materno text, ci text)');
        $db->statement('CREATE TABLE categorias_inventario (id integer primary key, nombre text)');
        $db->statement('CREATE TABLE servicios (id integer primary key, nombre text, precio_venta numeric, tipo_id integer, categoria_id integer, estado text)');
        $db->statement('CREATE TABLE ventas_clinicas_ordenes (id integer primary key autoincrement, venta_detalle_id text, unidad integer, paciente_id text, tipo text, cita_id integer unique, nombre text, procesada_en text, created_at text, updated_at text)');
        $db->statement('CREATE TABLE estudios (id text primary key, paciente_id text, codigo text unique, tipo text, nombre text, estado text, estado_detalle text, solicitado_por text, solicitado_en text, venta_detalle_id text, venta_detalle_unidad integer, created_at text, updated_at text, unique (venta_detalle_id, venta_detalle_unidad))');
        $db->statement('CREATE TABLE estudios_laboratorio (id text primary key, estudio_id text unique, created_at text, updated_at text)');
        $paciente = '33333333-3333-4333-8333-333333333333';
        $db->table('pacientes')->insert(['id' => $paciente, 'nombres' => 'Paciente QA', 'ci' => 'QA-001']);
        $db->statement('CREATE TABLE citas (id integer primary key, paciente_id text, doctor text, profesional_id text)');
        $db->table('citas')->insert(['id' => 1, 'paciente_id' => $paciente, 'doctor' => 'Medico QA']);
        (require database_path('migrations/2026_12_28_081537_create_prescripciones_consulta_tables.php'))->up();
        (require database_path('migrations/2026_12_23_145215_create_laboratorio_operacion_tables.php'))->up();
        $db->table('laboratorio_configuracion')->where('id', 1)->update(['contenido' => json_encode(['categorias' => [], 'tipos' => [['id' => 'hemo-config', 'inventarioId' => 'servicio-2', 'nombre' => 'HEMO', 'categoriaId' => '', 'activo' => true, 'parametros' => [['id' => 'leucocitos', 'nombre' => 'Leucocitos', 'tipo' => 'numero', 'unidad' => 'cel/uL', 'referencia' => '4000-10000']]]]])]);
        app(PrescripcionesConsulta::class)->registrar($db->table('citas')->first(), ['documentos' => ['ordenes' => [['tipo' => 'Laboratorio', 'detalle' => 'HEMO', 'estudios' => [['id' => 'hemo-config', 'nombre' => 'HEMO']]]]]]);
        $prescripcionId = $db->table('prescripciones_consulta')->value('id');
        $this->assertDatabaseCount('laboratorio_solicitudes', 0);
        $this->assertDatabaseCount('estudios', 0);
        $db->table('clientes')->where('id', $this->datos()['cliente_id'])->update(['paciente_id' => $paciente]);
        $db->table('tipos_inventario')->insert(['id' => 2, 'nombre' => 'LABORATORIOS', 'tipo_base' => 'SERVICIO', 'activo' => true]);
        $db->table('servicios')->insert(['id' => 2, 'nombre' => 'HEMO', 'precio_venta' => 120, 'tipo_id' => 2, 'estado' => 'ACTIVO']);
        $db->table('cajas')->where('id', 1)->update(['tipos_item' => '["Productos","Servicios"]']);
        $datos = $this->datos();
        $datos['detalles'] = [['servicio_id' => 2, 'cantidad' => 1, 'precio_unitario' => 120, 'prescripcion_id' => $prescripcionId]];
        unset($datos['caja_id'], $datos['almacen_id']);
        $datos['usar_asignacion_usuario'] = true;
        $datos['pagos'] = [['metodo' => 'Efectivo', 'monto' => 60], ['metodo' => 'QR', 'monto' => 60]];
        $this->getJson('/api/v1/recepcion/ventas/opciones')->assertOk()->assertJsonPath('asignacion_usuario.caja_id', 1)->assertJsonPath('asignacion_usuario.almacen_id', 1);
        $this->getJson('/api/v1/recepcion/clientes/'.$datos['cliente_id'].'/ventas')->assertOk()->assertJsonPath('prescripciones.0.estado', 'No pagado');
        $precioAlterado = $datos;
        $precioAlterado['detalles'][0]['precio_unitario'] = 1;
        $precioAlterado['pagos'] = [['metodo' => 'Efectivo', 'monto' => 1]];
        $this->postJson('/api/v1/recepcion/ventas', $precioAlterado)->assertUnprocessable();
        $this->assertDatabaseCount('carritos_venta', 0);
        $this->assertDatabaseCount('estudios', 0);
        $id = $this->postJson('/api/v1/recepcion/ventas', $datos)->assertCreated()->assertJsonPath('ordenes_pendientes', false)->json('data.id');
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertCreated()->assertJsonPath('data.id', $id)->assertJsonPath('ordenes_pendientes', false);
        $this->getJson('/api/v1/recepcion/ventas/solicitud/'.$datos['solicitud_id'])->assertOk()->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('carritos_venta', 1);
        $this->assertDatabaseCount('estudios', 1);
        $this->assertDatabaseHas('estudios', ['paciente_id' => $paciente, 'tipo' => 'LABORATORIO', 'nombre' => 'HEMO']);
        $this->assertDatabaseCount('estudios_laboratorio', 1);
        $this->assertDatabaseCount('laboratorio_solicitudes', 1);
        $ordenLaboratorio = json_decode($db->table('laboratorio_solicitudes')->value('contenido'), true);
        $this->assertSame('1', $ordenLaboratorio['consultaId']);
        $this->assertSame('Leucocitos', $ordenLaboratorio['estudios'][0]['resultados'][0]['parametro']);
        $this->getJson('/api/v1/recepcion/clientes/'.$datos['cliente_id'].'/ventas')->assertOk()->assertJsonPath('prescripciones.0.estado', 'Pagado');
        $duplicado = $datos;
        $duplicado['solicitud_id'] = '55555555-5555-4555-8555-555555555555';
        $this->postJson('/api/v1/recepcion/ventas', $duplicado)->assertConflict();
        $this->assertDatabaseCount('carritos_venta', 1);
        $db->table('ventas_clinicas_ordenes')->update(['procesada_en' => null]);
        $this->postJson('/api/v1/recepcion/ordenes/recuperar')->assertOk()->assertJsonPath('ventas_revisadas', 1)->assertJsonPath('pendientes', 0);
        $this->assertDatabaseCount('estudios', 1);
        unset($datos['detalles'][0]['prescripcion_id']);
        $db->statement('DROP TABLE estudios_laboratorio');
        $datos['solicitud_id'] = '44444444-4444-4444-8444-444444444444';
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertCreated()->assertJsonPath('ordenes_pendientes', true);
        $this->assertDatabaseCount('carritos_venta', 2);
        $this->assertDatabaseCount('estudios', 1);
        $db->statement('CREATE TABLE estudios_laboratorio (id text primary key, estudio_id text unique, created_at text, updated_at text)');
        $this->postJson('/api/v1/recepcion/ordenes/recuperar')->assertOk()->assertJsonPath('pendientes', 0);
        $this->assertDatabaseCount('estudios', 2);
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertCreated()->assertJsonPath('ordenes_pendientes', false);
        $this->assertDatabaseCount('carritos_venta', 2);
    }

    public function test_cobro_de_consulta_confirma_cita_y_evitar_doble_venta(): void
    {
        $db = DB::connection();
        $db->statement('ALTER TABLE clientes ADD COLUMN paciente_id text');
        $db->statement('ALTER TABLE tipos_inventario ADD COLUMN nombre text');
        $db->statement('CREATE TABLE pacientes (id text primary key)');
        $db->statement('CREATE TABLE citas (id integer primary key, paciente_id text, servicio_id integer, estado text, updated_at text)');
        $db->statement('CREATE TABLE categorias_inventario (id integer primary key, nombre text)');
        $db->statement('CREATE TABLE servicios (id integer primary key, nombre text, precio_venta numeric, tipo_id integer, categoria_id integer, estado text)');
        $db->statement('CREATE TABLE ventas_clinicas_ordenes (id integer primary key autoincrement, venta_detalle_id text, unidad integer, paciente_id text, tipo text, cita_id integer unique, nombre text, procesada_en text, created_at text, updated_at text)');
        $paciente = '33333333-3333-4333-8333-333333333333';
        $db->table('pacientes')->insert(['id' => $paciente]);
        $db->table('clientes')->where('id', $this->datos()['cliente_id'])->update(['paciente_id' => $paciente]);
        $db->table('tipos_inventario')->insert(['id' => 2, 'nombre' => 'CONSULTA', 'tipo_base' => 'SERVICIO', 'activo' => true]);
        $db->table('servicios')->insert(['id' => 2, 'nombre' => 'Consulta', 'precio_venta' => 120, 'tipo_id' => 2, 'estado' => 'ACTIVO']);
        $db->table('cajas')->where('id', 1)->update(['tipos_item' => '["Productos","Servicios"]']);
        $db->table('citas')->insert(['id' => 10, 'paciente_id' => $paciente, 'servicio_id' => 2, 'estado' => 'por_confirmar']);
        $datos = $this->datos();
        $datos['detalles'] = [['servicio_id' => 2, 'cita_id' => 10, 'cantidad' => 1, 'precio_unitario' => 120]];
        unset($datos['caja_id'], $datos['almacen_id']);
        $datos['usar_asignacion_usuario'] = true;
        $datos['pagos'] = [['metodo' => 'Efectivo', 'monto' => 60], ['metodo' => 'QR', 'monto' => 60]];
        $id = $this->postJson('/api/v1/recepcion/ventas', $datos)->assertCreated()->assertJsonPath('ordenes_pendientes', false)->json('data.id');
        $this->assertDatabaseHas('citas', ['id' => 10, 'estado' => 'confirmada']);
        $this->assertDatabaseHas('carritos_venta', ['id' => $id, 'caja_id' => 1, 'total' => 120]);
        $this->assertCount(2, json_decode($db->table('ventas_clinicas_solicitudes')->where('venta_id', $id)->value('pagos'), true));
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertCreated()->assertJsonPath('data.id', $id);
        $datos['solicitud_id'] = '55555555-5555-4555-8555-555555555555';
        $this->postJson('/api/v1/recepcion/ventas', $datos)->assertUnprocessable();
        $this->assertDatabaseCount('carritos_venta', 1);
    }
}
