<?php

namespace Tests\Feature;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Flows\Emergencias\ProcedimientosInventario;
use App\Flows\Farmacia\CatalogoCompartido;
use App\Http\Middleware\RegistrarAuditoriaAccion;
use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ProcedimientosEmergenciasTest extends TestCase
{
    use RefreshDatabase;

    private string $versionInicial;

    protected function beforeRefreshingDatabase(): void
    {
        $this->prepararReferenciasContablesDePrueba();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $schema = Schema::connection('usuarios');
        $schema->create('tipos_inventario', function (Blueprint $t): void {
            $t->id();
            $t->string('clave');
            $t->string('tipo_base');
            $t->boolean('activo');
        });
        $schema->create('sucursales_inventario', function (Blueprint $t): void {
            $t->id();
            $t->boolean('activo');
        });
        $schema->create('almacenes_inventario', function (Blueprint $t): void {
            $t->id();
            $t->integer('sucursal_id');
            $t->boolean('activo');
        });
        $schema->create('servicios', function (Blueprint $t): void {
            $t->id();
            $t->integer('tipo_id');
            $t->string('nombre');
            $t->string('estado');
            $t->text('descripcion');
            $t->decimal('precio_venta', 12, 2);
            $t->decimal('precio_servicio', 12, 2);
        });
        $schema->create('productos_base', function (Blueprint $t): void {
            $t->id();
            $t->integer('tipo_id');
            $t->string('estado');
        });
        $schema->create('items_inventario', function (Blueprint $t): void {
            $t->id();
            $t->integer('producto_base_id');
            $t->string('nombre_comercial');
            $t->string('estado');
        });
        $schema->create('procedimiento_insumos', function (Blueprint $t): void {
            $t->integer('servicio_id');
            $t->integer('item_id');
            $t->decimal('cantidad', 12, 3);
            $t->decimal('precio_unitario', 12, 2);
            $t->primary(['servicio_id', 'item_id']);
        });
        $schema->create('lotes_items', function (Blueprint $t): void {
            $t->id();
            $t->integer('item_id');
            $t->date('vencimiento')->nullable();
        });
        $schema->create('existencias_lote', function (Blueprint $t): void {
            $t->id();
            $t->integer('lote_id');
            $t->integer('almacen_id');
            $t->decimal('cantidad', 18, 3);
            $t->timestamps();
        });
        $schema->create('clinico_consumos_inventario', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->uuid('emergencia_id');
            $t->uuid('usuario_id');
            $t->integer('almacen_id');
            $t->integer('item_id');
            $t->decimal('cantidad', 18, 3);
            $t->string('huella');
            $t->json('datos_clinicos');
            $t->json('lotes');
            $t->timestamp('sincronizado_en')->nullable();
            $t->timestamps();
        });
        $db = DB::connection('usuarios');
        $db->table('tipos_inventario')->insert([['id' => 1, 'clave' => 'PROCEDIMIENTOS', 'tipo_base' => 'SERVICIO', 'activo' => true], ['id' => 2, 'clave' => 'INSUMOS', 'tipo_base' => 'INSUMO', 'activo' => true]]);
        $db->table('sucursales_inventario')->insert(['id' => 1, 'activo' => true]);
        $db->table('almacenes_inventario')->insert(['id' => 1, 'sucursal_id' => 1, 'activo' => true]);
        $db->table('servicios')->insert(['id' => 1, 'tipo_id' => 1, 'nombre' => 'PUESTA DE SUERO', 'estado' => 'ACTIVO', 'descripcion' => 'Paquete QA', 'precio_venta' => '76.50', 'precio_servicio' => '50.00']);
        $db->table('productos_base')->insert(['id' => 1, 'tipo_id' => 2, 'estado' => 'ACTIVO']);
        $db->table('items_inventario')->insert([['id' => 1, 'producto_base_id' => 1, 'nombre_comercial' => 'GUANTES', 'estado' => 'ACTIVO'], ['id' => 2, 'producto_base_id' => 1, 'nombre_comercial' => 'SUERO', 'estado' => 'ACTIVO']]);
        $db->table('procedimiento_insumos')->insert([['servicio_id' => 1, 'item_id' => 1, 'cantidad' => 2, 'precio_unitario' => '3.25'], ['servicio_id' => 1, 'item_id' => 2, 'cantidad' => 1, 'precio_unitario' => '20.00']]);
        $db->table('lotes_items')->insert([['id' => 1, 'item_id' => 1, 'vencimiento' => now()->subDay()->toDateString()], ['id' => 2, 'item_id' => 1, 'vencimiento' => now()->toDateString()], ['id' => 3, 'item_id' => 1, 'vencimiento' => now()->addDay()->toDateString()], ['id' => 4, 'item_id' => 2, 'vencimiento' => null]]);
        foreach ([1 => 100, 2 => 1, 3 => 4, 4 => 2] as $lote => $cantidad) {
            $db->table('existencias_lote')->insert(['id' => $lote, 'lote_id' => $lote, 'almacen_id' => 1, 'cantidad' => $cantidad]);
        }
        $this->versionInicial = app(ProcedimientosInventario::class)->buscar('suero')[0]['version'];
    }

    private function autenticar(): void
    {
        $this->withoutMiddleware([VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
        $this->actingAs(new GenericUser(['id' => '11111111-1111-4111-8111-111111111111', 'nombres' => 'Enfermeria', 'apellidos' => 'QA']));
        $this->partialMock(AccesoCompartido::class, function ($mock): void {
            $mock->shouldReceive('exigir')->with('11111111-1111-4111-8111-111111111111', 'SIGNOS_VITALES_REGISTRAR')->andReturnNull();
            $mock->shouldReceive('almacenesPermitidos')->andReturn([1]);
        });
    }

    private function crearCuenta(): string
    {
        $this->autenticar();

        return $this->postJson('/api/emergencias', ['cubiculo' => '6'])->assertCreated()->json('id');
    }

    private function datos(): array
    {
        return ['procedimientoId' => 1, 'almacenId' => 1, 'solicitudId' => '22222222-2222-4222-8222-222222222222', 'version' => $this->versionInicial];
    }

    public function test_carga_paquete_descontando_cada_item_una_vez_y_generando_un_solo_cargo(): void
    {
        $id = $this->crearCuenta();
        $url = "/api/emergencias/$id/procedimientos";
        $this->postJson($url, [...$this->datos(), 'precio' => 0.01])->assertOk()->assertJsonCount(1, 'consumos')->assertJsonCount(1, 'registrosEnfermeria')->assertJsonPath('consumos.0.precio', 76.5)->assertJsonPath('consumos.0.tipoServicio', 'PROCEDIMIENTOS');
        $this->postJson($url, $this->datos())->assertOk()->assertJsonCount(1, 'consumos');
        $db = DB::connection('usuarios');
        $this->assertSame(100.0, (float) $db->table('existencias_lote')->where('id', 1)->value('cantidad'));
        $this->assertSame(0.0, (float) $db->table('existencias_lote')->where('id', 2)->value('cantidad'));
        $this->assertSame(3.0, (float) $db->table('existencias_lote')->where('id', 3)->value('cantidad'));
        $this->assertSame(1.0, (float) $db->table('existencias_lote')->where('id', 4)->value('cantidad'));
        $this->assertSame(2, $db->table('clinico_consumos_inventario')->count());
        $this->assertSame(2.0, (float) $db->table('clinico_consumos_inventario')->where('item_id', 1)->value('cantidad'));
        $this->assertDatabaseCount('cargos_atencion_emergencia', 1);
        config(['services.contable.token' => str_repeat('x', 48)]);
        $this->withToken(str_repeat('x', 48))->getJson('/api/integraciones/contable/cuentas-emergencias')->assertOk()->assertJsonPath('data.0.total', 76.5)->assertJsonCount(1, 'data.0.detalles');
        $this->postJson($url, [...$this->datos(), 'procedimientoId' => 2])->assertConflict();
    }

    public function test_falta_de_un_componente_revierte_todas_las_salidas_y_no_cobra(): void
    {
        $id = $this->crearCuenta();
        $db = DB::connection('usuarios');
        $db->table('lotes_items')->where('id', 4)->update(['vencimiento' => now()->subDay()->toDateString()]);
        $this->postJson("/api/emergencias/$id/procedimientos", $this->datos())->assertUnprocessable()->assertJsonValidationErrors('stock');
        $this->assertSame(1.0, (float) $db->table('existencias_lote')->where('id', 2)->value('cantidad'));
        $this->assertSame(4.0, (float) $db->table('existencias_lote')->where('id', 3)->value('cantidad'));
        $this->assertSame(0, $db->table('clinico_consumos_inventario')->count());
        $this->assertDatabaseCount('cargos_atencion_emergencia', 0);
    }

    public function test_rechaza_paquete_modificado_despues_de_la_confirmacion(): void
    {
        $id = $this->crearCuenta();
        DB::connection('usuarios')->table('servicios')->where('id', 1)->update(['precio_venta' => '90.00']);
        $this->postJson("/api/emergencias/$id/procedimientos", $this->datos())->assertConflict();
        $this->assertDatabaseCount('cargos_atencion_emergencia', 0);
        $this->assertSame(0, DB::connection('usuarios')->table('clinico_consumos_inventario')->count());
    }

    public function test_recupera_el_paquete_desde_sus_movimientos_sin_duplicar_el_cargo(): void
    {
        $id = $this->crearCuenta();
        $this->postJson("/api/emergencias/$id/procedimientos", $this->datos())->assertOk();
        DB::connection('usuarios')->table('clinico_consumos_inventario')->update(['sincronizado_en' => null]);
        $ingreso = json_decode(DB::table('emergencias')->where('id', $id)->value('datos_ingreso'), true);
        $ingreso['consumos'] = [];
        $ingreso['registrosEnfermeria'] = [];
        DB::table('emergencias')->where('id', $id)->update(['datos_ingreso' => json_encode($ingreso)]);
        DB::table('cargos_atencion_emergencia')->delete();
        $this->postJson('/api/emergencias/recuperar-consumos-inventario')->assertOk()->assertJsonPath('recuperados', 2);
        $this->postJson("/api/emergencias/$id/procedimientos", $this->datos())->assertOk()->assertJsonCount(1, 'consumos')->assertJsonCount(1, 'registrosEnfermeria');
        $this->assertDatabaseCount('cargos_atencion_emergencia', 1);
    }

    public function test_rechaza_almacen_no_autorizado_insumo_inactivo_y_cuenta_cerrada(): void
    {
        $id = $this->crearCuenta();
        $url = "/api/emergencias/$id/procedimientos";
        $this->postJson($url, [...$this->datos(), 'almacenId' => 2])->assertForbidden();
        DB::connection('usuarios')->table('items_inventario')->where('id', 2)->update(['estado' => 'INACTIVO']);
        $this->postJson($url, $this->datos())->assertUnprocessable();
        $this->postJson("/api/emergencias/$id/cierre", ['condicionEgreso' => 'vivo', 'causaEgreso' => 'hospitalaria'])->assertOk();
        $this->postJson($url, $this->datos())->assertUnprocessable();
        $this->assertDatabaseCount('cargos_atencion_emergencia', 0);
    }

    public function test_buscador_es_limitado_y_no_carga_catalogo_completo(): void
    {
        $this->autenticar();
        $this->getJson('/api/emergencias/procedimientos')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/emergencias/procedimientos?buscar=suero')->assertOk()->assertJsonCount(1, 'data')->assertJsonCount(2, 'data.0.insumos');
        for ($i = 2; $i <= 8; $i++) {
            DB::connection('usuarios')->table('servicios')->insert(['id' => $i, 'tipo_id' => 1, 'nombre' => 'SUERO QA '.$i, 'estado' => 'ACTIVO', 'descripcion' => 'QA', 'precio_venta' => 50, 'precio_servicio' => 50]);
        }
        $this->getJson('/api/emergencias/procedimientos?buscar=suero')->assertOk()->assertJsonCount(5, 'data');
    }

    public function test_exige_sesion_y_permiso_y_bloquea_cargo_directo_sin_descuento(): void
    {
        $this->getJson('/api/emergencias/procedimientos?buscar=suero')->assertUnauthorized();
        $id = $this->crearCuenta();
        $this->mock(CatalogoCompartido::class)->shouldReceive('obtener')->andReturn([['id' => 'servicio-1', 'tipoServicio' => 'PROCEDIMIENTOS']]);
        $this->postJson("/api/emergencias/$id/consumos", ['itemId' => 'servicio-1', 'cantidad' => 1, 'porHora' => false, 'registroId' => $this->datos()['solicitudId']])->assertUnprocessable();
        $this->mock(AccesoCompartido::class)->shouldReceive('exigir')->andThrow(new HttpException(403));
        $this->postJson("/api/emergencias/$id/procedimientos", $this->datos())->assertForbidden();
        $this->assertDatabaseCount('cargos_atencion_emergencia', 0);
    }
}
