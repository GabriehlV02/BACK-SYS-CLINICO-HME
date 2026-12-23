<?php

namespace Tests\Feature;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Http\Middleware\RegistrarAuditoriaAccion;
use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AlmacenInternoTest extends TestCase
{
    private const USUARIO = '11111111-1111-4111-8111-111111111111';

    private const UNIDAD = '22222222-2222-4222-8222-222222222222';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
        $this->actingAs(new GenericUser(['id' => self::USUARIO]));
    }

    private function preparar(): array
    {
        $db = DB::connection('usuarios');
        foreach ([
            'sucursales_inventario (id bigint primary key, nombre text, activo boolean)',
            'almacenes_inventario (id bigint primary key, sucursal_id bigint, nombre text, activo boolean, tipos_item jsonb)',
            'tipos_inventario (id uuid primary key, nombre text, tipo_base text, activo boolean)',
            'unidades_inventario (id uuid primary key, nombre text, activo boolean)',
            'productos_base (id bigserial primary key, clave text unique, nombre text, tipo_id uuid, estado text, created_at timestamp, updated_at timestamp)',
            'items_inventario (id bigserial primary key, producto_base_id bigint, nombre_comercial text, marca text, presentacion text, clave text, descripcion text, unidad_id uuid, codigo_barras text unique, precio_1 numeric(12,2), precio_2 numeric(12,2), precio_3 numeric(12,2), estado text, created_at timestamp, updated_at timestamp, unique(producto_base_id, clave))',
            'medicamento_componentes (item_id bigint, posicion smallint)',
            'lotes_items (id bigserial primary key, item_id bigint, numero text, clave text, vencimiento date, precio_1 numeric(12,2), precio_2 numeric(12,2), precio_3 numeric(12,2), created_at timestamp, updated_at timestamp)',
            'existencias_lote (id bigserial primary key, lote_id bigint, almacen_id bigint, cantidad numeric(18,3), fecha_ingreso date, costo_unitario numeric, created_at timestamp, updated_at timestamp)',
            'ingresos_stock (id bigserial primary key, solicitud_id uuid unique, huella text, fecha date, proveedor text, almacen_id bigint, almacen_nombre text, usuario_id uuid, total numeric, created_at timestamp, updated_at timestamp)',
            'detalles_ingreso_stock (id bigserial primary key, ingreso_id bigint, lote_id bigint, cantidad numeric, subtotal numeric, costo_unitario numeric, datos jsonb, created_at timestamp, updated_at timestamp)',
        ] as $tabla) {
            $db->statement('CREATE TABLE '.$tabla);
        }
        (require database_path('migrations/2026_12_23_160407_create_clinico_items_almacen_interno_table.php'))->up();
        $db->table('sucursales_inventario')->insert(['id' => 1, 'nombre' => 'HOSPITAL', 'activo' => true]);
        $db->table('almacenes_inventario')->insert(['id' => 1, 'sucursal_id' => 1, 'nombre' => 'INTERNO', 'activo' => true, 'tipos_item' => '["Productos", "Insumos"]']);
        $db->table('tipos_inventario')->insert([
            ['id' => (string) Str::uuid(), 'nombre' => 'OBJETOS', 'tipo_base' => 'PRODUCTO', 'activo' => true],
            ['id' => (string) Str::uuid(), 'nombre' => 'INSUMOS', 'tipo_base' => 'INSUMO', 'activo' => true],
        ]);
        $db->table('unidades_inventario')->insert(['id' => self::UNIDAD, 'nombre' => 'UNIDAD', 'activo' => true]);
        $this->autorizar(true, [1]);

        return ['solicitud' => (string) Str::uuid(), 'tipo' => 'objeto', 'nombre' => 'Lámpara de escritorio', 'unidad_id' => self::UNIDAD,
            'controla_vencimiento' => false, 'controla_lote' => false, 'caracteristicas' => ['material' => 'Metal', 'color' => 'Blanco'],
            'almacen' => 1, 'cantidad' => '2', 'costo' => '25.50'];
    }

    private function autorizar(bool $administrador, ?array $permitidos): void
    {
        $acceso = $this->mock(AccesoCompartido::class);
        $acceso->shouldReceive('esAdministrador')->andReturn($administrador);
        $acceso->shouldReceive('conexion')->andReturn(DB::connection('usuarios'));
        $acceso->shouldReceive('almacenesPermitidos')->andReturn($permitidos);
    }

    private function crear(array $datos): int
    {
        return $this->postJson('/api/v1/almacen-interno/items', $datos)->assertCreated()->json('id');
    }

    public function test_registra_una_lampara_sin_datos_farmaceuticos_ni_vencimiento_y_sin_duplicar_reintentos(): void
    {
        $datos = $this->preparar();
        $item = $this->crear($datos);
        $this->postJson('/api/v1/almacen-interno/items', $datos)->assertCreated()->assertJsonPath('id', $item);
        $this->assertDatabaseCount('items_inventario', 1, 'usuarios');
        $this->assertDatabaseCount('ingresos_stock', 1, 'usuarios');
        $this->assertDatabaseCount('medicamento_componentes', 0, 'usuarios');
        $this->assertDatabaseHas('lotes_items', ['item_id' => $item, 'vencimiento' => null, 'numero' => null], 'usuarios');
        $this->assertDatabaseHas('existencias_lote', ['cantidad' => 2, 'costo_unitario' => 25.50], 'usuarios');
        $this->assertDatabaseHas('ingresos_stock', ['total' => 51], 'usuarios');
        $this->getJson('/api/v1/almacen-interno/items?almacen=1')->assertOk()->assertJsonPath('data.0.tipo', 'objeto')
            ->assertJsonPath('data.0.caracteristicas.material', 'Metal')->assertJsonPath('data.0.controla_vencimiento', false);
    }

    public function test_registra_shampoo_con_vencimiento_y_lote_solo_si_se_habilitan(): void
    {
        $datos = $this->preparar();
        $datos = array_replace($datos, ['tipo' => 'higiene', 'nombre' => 'Shampoo', 'controla_vencimiento' => true, 'controla_lote' => true,
            'caracteristicas' => ['contenido' => '500 ml'], 'vence' => '2028-04-30', 'lote' => 'SH-24']);
        $item = $this->crear($datos);
        $this->assertDatabaseHas('lotes_items', ['item_id' => $item, 'numero' => 'SH-24', 'vencimiento' => '2028-04-30'], 'usuarios');
        $this->getJson('/api/v1/almacen-interno/items?almacen=1')->assertOk()->assertJsonPath('data.0.tipo_base', 'INSUMO')
            ->assertJsonPath('data.0.vencimiento', '2028-04-30')->assertJsonPath('data.0.caracteristicas.contenido', '500 ml');
    }

    public function test_exige_fecha_y_lote_cuando_sus_controles_estan_activos(): void
    {
        $datos = $this->preparar();
        $this->postJson('/api/v1/almacen-interno/items', array_replace($datos, ['tipo' => 'higiene', 'caracteristicas' => [], 'controla_vencimiento' => true, 'controla_lote' => true]))
            ->assertUnprocessable()->assertJsonValidationErrors(['vence', 'lote']);
        $this->assertDatabaseCount('items_inventario', 0, 'usuarios');
    }

    public function test_rechaza_fecha_y_caracteristicas_que_no_aplican_a_un_objeto(): void
    {
        $datos = $this->preparar();
        $this->postJson('/api/v1/almacen-interno/items', array_replace($datos, ['controla_vencimiento' => true, 'vence' => '2028-04-30', 'caracteristicas' => ['concentracion' => '500 mg']]))
            ->assertUnprocessable()->assertJsonValidationErrors(['controla_vencimiento', 'vence', 'caracteristicas']);
        $this->assertDatabaseCount('items_inventario', 0, 'usuarios');
    }

    public function test_permite_consumible_sin_caducidad_si_se_desactiva_el_control(): void
    {
        $datos = $this->preparar();
        $item = $this->crear(array_replace($datos, ['tipo' => 'insumo', 'nombre' => 'Paño', 'caracteristicas' => []]));
        $this->assertDatabaseHas('lotes_items', ['item_id' => $item, 'vencimiento' => null], 'usuarios');
    }

    public function test_equipo_con_serie_se_registra_individualmente(): void
    {
        $datos = $this->preparar();
        $datos = array_replace($datos, ['tipo' => 'equipo', 'caracteristicas' => ['serie' => 'EQ-1', 'potencia' => '12 W']]);
        $this->postJson('/api/v1/almacen-interno/items', $datos)->assertUnprocessable()->assertJsonPath('message', 'Un equipo con número de serie debe registrarse con cantidad 1.');
        $this->crear(array_replace($datos, ['cantidad' => '1']));
    }

    public function test_rechaza_almacen_incompatible_y_revierte_todo_el_registro(): void
    {
        $datos = $this->preparar();
        DB::connection('usuarios')->table('almacenes_inventario')->where('id', 1)->update(['tipos_item' => '["Insumos"]']);
        $this->postJson('/api/v1/almacen-interno/items', $datos)->assertUnprocessable();
        $this->assertDatabaseCount('productos_base', 0, 'usuarios');
        $this->assertDatabaseCount('ingresos_stock', 0, 'usuarios');
    }

    public function test_restringe_lectura_y_registro_a_almacenes_autorizados(): void
    {
        $datos = $this->preparar();
        $this->autorizar(true, []);
        $this->getJson('/api/v1/almacen-interno/items?almacen=1')->assertForbidden();
        $this->getJson('/api/v1/almacen-interno/opciones')->assertOk()->assertJsonCount(0, 'almacenes');
        $this->postJson('/api/v1/almacen-interno/items', $datos)->assertUnprocessable();
        $this->assertDatabaseCount('items_inventario', 0, 'usuarios');
    }

    public function test_rechaza_usuario_sin_permiso_de_administracion(): void
    {
        $this->autorizar(false, []);
        $this->getJson('/api/v1/almacen-interno/opciones')->assertForbidden();
        $this->postJson('/api/v1/almacen-interno/items', [])->assertForbidden();
    }

    public function test_rechaza_solicitud_sin_usuario(): void
    {
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/almacen-interno/opciones')->assertUnauthorized();
    }

    public function test_editar_conserva_existencias_y_rechaza_version_obsoleta(): void
    {
        $datos = $this->preparar();
        $this->freezeTime();
        $item = $this->crear($datos);
        $version = DB::connection('usuarios')->table('items_inventario')->where('id', $item)->value('updated_at');
        $edicion = array_replace($datos, ['version' => $version, 'nombre' => 'Lámpara blanca', 'cantidad' => 500]);
        $this->travel(1)->seconds();
        $this->putJson('/api/v1/almacen-interno/items/'.$item, $edicion)->assertOk();
        $this->assertDatabaseHas('items_inventario', ['id' => $item, 'nombre_comercial' => 'Lámpara blanca'], 'usuarios');
        $this->assertDatabaseHas('existencias_lote', ['cantidad' => 2], 'usuarios');
        $this->putJson('/api/v1/almacen-interno/items/'.$item, $edicion)->assertConflict();
    }

    public function test_no_oculta_caducidad_registrada_al_editar(): void
    {
        $datos = $this->preparar();
        $datos = array_replace($datos, ['tipo' => 'higiene', 'caracteristicas' => [], 'controla_vencimiento' => true, 'vence' => '2028-04-30']);
        $item = $this->crear($datos);
        $version = DB::connection('usuarios')->table('items_inventario')->where('id', $item)->value('updated_at');
        $this->putJson('/api/v1/almacen-interno/items/'.$item, array_replace($datos, ['version' => $version, 'controla_vencimiento' => false]))->assertUnprocessable();
        $this->assertDatabaseHas('lotes_items', ['item_id' => $item, 'vencimiento' => '2028-04-30'], 'usuarios');
    }

    public function test_no_muestra_medicamentos_en_el_inventario_interno(): void
    {
        $datos = $this->preparar();
        $item = $this->crear($datos);
        DB::connection('usuarios')->table('medicamento_componentes')->insert(['item_id' => $item, 'posicion' => 1]);
        $this->getJson('/api/v1/almacen-interno/items?almacen=1')->assertOk()->assertJsonCount(0, 'data');
        $version = DB::connection('usuarios')->table('items_inventario')->where('id', $item)->value('updated_at');
        $this->putJson('/api/v1/almacen-interno/items/'.$item, [...$datos, 'version' => $version])->assertUnprocessable();
    }

    public function test_barra_duplicada_no_deja_ingresos_parciales(): void
    {
        $datos = $this->preparar();
        $datos['barras'] = 'COD-1';
        $this->crear($datos);
        $this->postJson('/api/v1/almacen-interno/items', array_replace($datos, ['solicitud' => (string) Str::uuid()]))->assertUnprocessable();
        $this->assertDatabaseCount('items_inventario', 1, 'usuarios');
        $this->assertDatabaseCount('ingresos_stock', 1, 'usuarios');
    }
}
