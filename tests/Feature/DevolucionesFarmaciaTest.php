<?php

namespace Tests\Feature;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Http\Middleware\RegistrarAuditoriaAccion;
use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DevolucionesFarmaciaTest extends TestCase
{
    private ?array $permitidos = null;

    private bool $puedeGestionar = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
        $this->actingAs(new GenericUser(['id' => '11111111-1111-4111-8111-111111111111', 'nombres' => 'ENFERMERA', 'apellidos' => 'QA']));
        $db = DB::connection('usuarios');
        foreach ([
            'sucursales_inventario (id bigint primary key, nombre text, activo boolean)',
            'almacenes_inventario (id bigint primary key, sucursal_id bigint, nombre text, tipos_item text, activo boolean)',
            'tipos_inventario (id bigint primary key, tipo_base text)',
            'productos_base (id bigint primary key, tipo_id bigint)',
            'unidades_inventario (id bigint primary key, nombre text)',
            'items_inventario (id bigint primary key, producto_base_id bigint, unidad_id bigint, nombre_comercial text)',
            'lotes_items (id bigint primary key, item_id bigint, numero text, vencimiento date)',
            'existencias_lote (id bigserial primary key, almacen_id bigint, lote_id bigint, cantidad numeric(18,3), costo_unitario numeric(14,4), fecha_ingreso date, created_at timestamp, updated_at timestamp, unique (almacen_id,lote_id))',
        ] as $tabla) {
            $db->statement('CREATE TABLE '.$tabla);
        }
        (require database_path('migrations/2026_12_08_170711_create_farmacia_devoluciones_table.php'))->up();
        $db->table('sucursales_inventario')->insert(['id' => 1, 'nombre' => 'HOSPITAL', 'activo' => true]);
        $db->table('almacenes_inventario')->insert([
            ['id' => 1, 'sucursal_id' => 1, 'nombre' => 'ENFERMERIA', 'tipos_item' => '["Productos","Insumos"]', 'activo' => true],
            ['id' => 2, 'sucursal_id' => 1, 'nombre' => 'FARMACIA', 'tipos_item' => '["Productos","Insumos"]', 'activo' => true],
            ['id' => 3, 'sucursal_id' => 1, 'nombre' => 'RESERVA', 'tipos_item' => '["Productos"]', 'activo' => true],
        ]);
        $db->table('tipos_inventario')->insert(['id' => 1, 'tipo_base' => 'PRODUCTO']);
        $db->table('productos_base')->insert(['id' => 1, 'tipo_id' => 1]);
        $db->table('unidades_inventario')->insert(['id' => 1, 'nombre' => 'AMPOLLA']);
        $db->table('items_inventario')->insert(['id' => 1, 'producto_base_id' => 1, 'unidad_id' => 1, 'nombre_comercial' => 'MEDICAMENTO QA']);
        $db->table('lotes_items')->insert([['id' => 1, 'item_id' => 1, 'numero' => 'LOTE-A', 'vencimiento' => null], ['id' => 2, 'item_id' => 1, 'numero' => 'LOTE-VENCIDO', 'vencimiento' => '2020-01-01']]);
        $db->table('existencias_lote')->insert([
            ['almacen_id' => 1, 'lote_id' => 1, 'cantidad' => 5, 'costo_unitario' => 10],
            ['almacen_id' => 1, 'lote_id' => 2, 'cantidad' => 3, 'costo_unitario' => 8],
            ['almacen_id' => 2, 'lote_id' => 1, 'cantidad' => 2, 'costo_unitario' => 20],
        ]);
        $mock = $this->mock(AccesoCompartido::class);
        $mock->shouldReceive('conexion')->andReturn($db);
        $mock->shouldReceive('almacenesPermitidos')->andReturnUsing(fn () => $this->permitidos);
        $mock->shouldReceive('exigir')->withArgs(fn (string $id, string $permiso): bool => $permiso === 'FARMACIA_GESTIONAR')->andReturnUsing(function (): void {
            abort_unless($this->puedeGestionar, 403);
        });
    }

    private function datos(): array
    {
        return ['solicitud_id' => '22222222-2222-4222-8222-222222222222', 'almacen_origen_id' => 1, 'almacen_destino_id' => 2, 'motivo' => 'sobrante de sala', 'detalles' => [['lote_id' => 1, 'cantidad' => 1.5], ['lote_id' => 2, 'cantidad' => 2]]];
    }

    public function test_devuelve_varios_lotes_sin_duplicar_y_comparte_el_historial(): void
    {
        $datos = $this->datos();
        $this->postJson('/api/v1/farmacia/devoluciones', $datos)->assertCreated()->assertJsonPath('data.motivo', 'SOBRANTE DE SALA')->assertJsonPath('data.responsable', 'ENFERMERA QA')->assertJsonCount(2, 'data.movimientos');
        $this->postJson('/api/v1/farmacia/devoluciones', $datos)->assertCreated();
        $this->assertDatabaseCount('farmacia_devoluciones', 1, 'usuarios');
        $this->assertDatabaseHas('existencias_lote', ['almacen_id' => 1, 'lote_id' => 1, 'cantidad' => 3.5], 'usuarios');
        $this->assertDatabaseHas('existencias_lote', ['almacen_id' => 2, 'lote_id' => 1, 'cantidad' => 3.5, 'costo_unitario' => 15.7143], 'usuarios');
        $this->assertDatabaseHas('existencias_lote', ['almacen_id' => 1, 'lote_id' => 2, 'cantidad' => 1], 'usuarios');
        $this->assertDatabaseHas('existencias_lote', ['almacen_id' => 2, 'lote_id' => 2, 'cantidad' => 2, 'costo_unitario' => 8], 'usuarios');
        $this->assertDatabaseHas('lotes_items', ['id' => 2, 'vencimiento' => '2020-01-01'], 'usuarios');
        $this->actingAs(new GenericUser(['id' => '33333333-3333-4333-8333-333333333333', 'nombres' => 'OTRA PC']));
        $this->getJson('/api/v1/farmacia/devoluciones')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.movimientos.1.lote', 'LOTE-VENCIDO');
        $this->postJson('/api/v1/farmacia/devoluciones', $datos)->assertConflict();
    }

    public function test_revierte_toda_la_operacion_si_un_lote_no_alcanza(): void
    {
        $datos = $this->datos();
        $datos['detalles'][1]['cantidad'] = 4;
        $this->postJson('/api/v1/farmacia/devoluciones', $datos)->assertUnprocessable();
        $this->assertDatabaseCount('farmacia_devoluciones', 0, 'usuarios');
        $this->assertDatabaseHas('existencias_lote', ['almacen_id' => 1, 'lote_id' => 1, 'cantidad' => 5], 'usuarios');
        $this->assertDatabaseHas('existencias_lote', ['almacen_id' => 2, 'lote_id' => 1, 'cantidad' => 2], 'usuarios');
    }

    public function test_valida_cantidades_lotes_y_almacenes(): void
    {
        foreach ([0, -1, 0.0001] as $cantidad) {
            $datos = $this->datos();
            $datos['detalles'][0]['cantidad'] = $cantidad;
            $this->postJson('/api/v1/farmacia/devoluciones', $datos)->assertUnprocessable();
        }
        $this->postJson('/api/v1/farmacia/devoluciones', [...$this->datos(), 'almacen_destino_id' => 1])->assertUnprocessable();
        $this->postJson('/api/v1/farmacia/devoluciones', [...$this->datos(), 'detalles' => [['lote_id' => 1, 'cantidad' => 1], ['lote_id' => 1, 'cantidad' => 1]]])->assertUnprocessable();
        $this->postJson('/api/v1/farmacia/devoluciones', [...$this->datos(), 'detalles' => [['lote_id' => 999, 'cantidad' => 1]]])->assertUnprocessable();
        $this->assertDatabaseCount('farmacia_devoluciones', 0, 'usuarios');
    }

    public function test_restringe_permisos_y_ambos_almacenes(): void
    {
        $this->permitidos = [1];
        $this->getJson('/api/v1/farmacia/devoluciones/almacenes')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/farmacia/devoluciones/productos?almacen_id=2')->assertForbidden();
        $this->postJson('/api/v1/farmacia/devoluciones', $this->datos())->assertForbidden();
        $this->permitidos = null;
        DB::connection('usuarios')->table('almacenes_inventario')->where('id', 2)->update(['activo' => false]);
        $this->postJson('/api/v1/farmacia/devoluciones', $this->datos())->assertForbidden();
        $this->puedeGestionar = false;
        $this->getJson('/api/v1/farmacia/devoluciones')->assertForbidden();
        $this->getJson('/api/v1/farmacia/devoluciones/almacenes')->assertForbidden();
        $this->postJson('/api/v1/farmacia/devoluciones', $this->datos())->assertForbidden();
    }

    public function test_catalogo_es_del_origen_e_incluye_vencidos_para_devolverlos(): void
    {
        $this->getJson('/api/v1/farmacia/devoluciones/productos?almacen_id=1')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/farmacia/devoluciones/productos?almacen_id=2')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.lote', 'LOTE-A');
        $this->getJson('/api/v1/farmacia/devoluciones/productos?almacen_id=1&buscar=ITM-000001')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/farmacia/devoluciones/productos?almacen_id=1&buscar=VENCIDO')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/farmacia/devoluciones/productos?almacen_id=3')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_rechaza_destino_incompatible_y_reutilizar_solicitud_con_otros_datos(): void
    {
        DB::connection('usuarios')->table('almacenes_inventario')->where('id', 2)->update(['tipos_item' => '["Servicios"]']);
        $this->postJson('/api/v1/farmacia/devoluciones', $this->datos())->assertUnprocessable();
        DB::connection('usuarios')->table('almacenes_inventario')->where('id', 2)->update(['tipos_item' => '["Productos"]']);
        $this->postJson('/api/v1/farmacia/devoluciones', $this->datos())->assertCreated();
        $this->postJson('/api/v1/farmacia/devoluciones', [...$this->datos(), 'motivo' => 'Otro motivo'])->assertConflict();
        $this->permitidos = [3];
        $this->getJson('/api/v1/farmacia/devoluciones')->assertOk()->assertJsonCount(0, 'data');
    }
}
