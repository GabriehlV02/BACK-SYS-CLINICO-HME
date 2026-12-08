<?php

namespace Tests\Feature;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Http\Controllers\VentaProductosRecepcionController;
use App\Http\Middleware\RegistrarAuditoriaAccion;
use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class InventarioCocinaTest extends TestCase
{
    public function createApplication()
    {
        $app = require __DIR__.'/../../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        (require database_path('migrations/2026_12_07_180000_create_inventario_propio_cocina.php'))->up();
        Schema::create('usuarios_sistema', function (Blueprint $tabla): void {
            $tabla->uuid('id')->primary();
            $tabla->string('nombres');
            $tabla->string('apellidos')->nullable();
            $tabla->string('estado');
            $tabla->string('tipo_usuario');
        });
        $this->withoutMiddleware([VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
        $this->actingAs(new GenericUser(['id' => '00000000-0000-4000-8000-000000000001']));
        $this->mock(VentaProductosRecepcionController::class)->shouldReceive('autorizar')->andReturn(true);
        $this->mock(AccesoCompartido::class)->shouldReceive('conexion')->andReturn(DB::connection());
        Storage::fake('local');
    }

    private function producto(): int
    {
        return $this->postJson('/api/v1/cocina/inventario', ['solicitud_id' => (string) Str::uuid(), 'nombre' => 'Producto cocina QA', 'cantidad' => 10, 'precio_compra' => 2, 'precio_venta' => 5])->assertCreated()->json('data.id');
    }

    public function test_registra_producto_foto_y_carga_stock_sin_duplicar_reintento(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6xGAAAAAASUVORK5CYII=');
        $datos = ['solicitud_id' => (string) Str::uuid(), 'nombre' => 'Jugo', 'cantidad' => 2, 'precio_compra' => 3.5, 'precio_venta' => 6, 'foto' => UploadedFile::fake()->createWithContent('producto.png', $png)];
        $id = $this->post('/api/v1/cocina/inventario', $datos, ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.tiene_foto', true)->json('data.id');
        $this->get('/api/v1/cocina/inventario/'.$id.'/foto')->assertOk();
        $carga = ['solicitud_id' => (string) Str::uuid(), 'cantidad' => 3, 'precio_compra' => 4, 'precio_venta' => 7];
        $this->postJson('/api/v1/cocina/inventario/'.$id.'/stock', $carga)->assertOk();
        $this->postJson('/api/v1/cocina/inventario/'.$id.'/stock', $carga)->assertOk();
        $this->assertEquals(5, DB::table('cocina_productos')->find($id)->stock);
        $this->assertEquals(7, DB::table('cocina_productos')->find($id)->precio_venta);
        $this->assertSame(2, DB::table('cocina_movimientos_propios')->count());
        $this->postJson('/api/v1/cocina/inventario/'.$id.'/stock', [...$carga, 'cantidad' => 99])->assertConflict();
    }

    public function test_rechaza_cero_negativos_y_decimales_excesivos_sin_alterar_stock(): void
    {
        $id = $this->producto();
        foreach ([0, -1, '0.0001'] as $cantidad) {
            $this->postJson('/api/v1/cocina/inventario/'.$id.'/stock', ['solicitud_id' => (string) Str::uuid(), 'cantidad' => $cantidad, 'precio_compra' => 2, 'precio_venta' => 5])->assertUnprocessable();
        }
        foreach (['precio_compra', 'precio_venta'] as $campo) {
            $this->postJson('/api/v1/cocina/inventario/'.$id.'/stock', ['solicitud_id' => (string) Str::uuid(), 'cantidad' => 1, 'precio_compra' => 2, 'precio_venta' => 5, $campo => 0])->assertUnprocessable();
        }
        $this->assertEquals(10, DB::table('cocina_productos')->find($id)->stock);
    }

    public function test_venta_descuenta_stock_una_sola_vez_y_no_utiliza_tablas_contables(): void
    {
        $id = $this->producto();
        $venta = ['solicitud_id' => (string) Str::uuid(), 'a_cuenta' => false, 'metodo' => 'Efectivo', 'detalles' => [['producto_id' => $id, 'cantidad' => 2, 'precio_unitario' => 5]]];
        $this->postJson('/api/v1/cocina/ventas-propias', $venta)->assertCreated();
        $this->postJson('/api/v1/cocina/ventas-propias', $venta)->assertCreated();
        $this->assertEquals(8, DB::table('cocina_productos')->find($id)->stock);
        $this->assertEquals(10, DB::table('cocina_ventas_propias')->first()->total);
        $this->assertSame(1, DB::table('cocina_ventas_propias')->count());
        $this->assertFalse(Schema::hasTable('carritos_venta'));
    }

    public function test_rechaza_sobregiro_y_precio_desactualizado_sin_venta_parcial(): void
    {
        $id = $this->producto();
        foreach ([[11, 5], [1, 4]] as [$cantidad, $precio]) {
            $this->postJson('/api/v1/cocina/ventas-propias', ['solicitud_id' => (string) Str::uuid(), 'a_cuenta' => false, 'metodo' => 'QR', 'detalles' => [['producto_id' => $id, 'cantidad' => $cantidad, 'precio_unitario' => $precio]]])->assertUnprocessable();
        }
        $this->assertEquals(10, DB::table('cocina_productos')->find($id)->stock);
        $this->assertSame(0, DB::table('cocina_ventas_propias')->count());
    }

    public function test_a_cuenta_exige_usuario_y_aparece_en_cuentas_propias(): void
    {
        $id = $this->producto();
        $usuario = (string) Str::uuid();
        DB::table('usuarios_sistema')->insert(['id' => $usuario, 'nombres' => 'Personal QA', 'estado' => 'ACTIVO', 'tipo_usuario' => 'EMPRESA']);
        $venta = ['solicitud_id' => (string) Str::uuid(), 'a_cuenta' => true, 'detalles' => [['producto_id' => $id, 'cantidad' => 1, 'precio_unitario' => 5]]];
        $this->postJson('/api/v1/cocina/ventas-propias', $venta)->assertUnprocessable();
        $this->postJson('/api/v1/cocina/ventas-propias', [...$venta, 'usuario_deudor_id' => $usuario])->assertCreated();
        $this->getJson('/api/v1/cocina/cuentas-propias')->assertOk()->assertJsonPath('data.0.nombre_personal', 'Personal QA');
    }

    private function ventaReporte(string $fecha, float $total, bool $aCuenta = false): void
    {
        $id = (string) Str::uuid();
        DB::table('cocina_ventas_propias')->insert(['id' => $id, 'solicitud_id' => $id, 'huella' => str_repeat('a', 64), 'codigo' => 'QA-'.$id,
            'total' => $total, 'a_cuenta' => $aCuenta, 'metodo' => $aCuenta ? null : 'Efectivo', 'creado_por' => '00000000-0000-4000-8000-000000000001',
            'detalles' => '[]', 'created_at' => $fecha, 'updated_at' => $fecha]);
    }

    public function test_reporte_ventas_agrupa_por_dia_y_distingue_pagado_de_a_cuenta(): void
    {
        $this->ventaReporte('2026-12-07 00:00:00', 10);
        $this->ventaReporte('2026-12-07 23:59:59', 5, true);
        $this->ventaReporte('2026-12-06 23:59:59', 99);
        $resultado = $this->getJson('/api/v1/cocina/reportes/ventas?desde=2026-12-07&hasta=2026-12-07')->assertOk()->json();
        $this->assertCount(1, $resultado['data']);
        $this->assertSame('2026-12-07', $resultado['data'][0]['fecha']);
        $this->assertEquals(2, $resultado['resumen']['ventas']);
        $this->assertEquals(15, $resultado['resumen']['total']);
        $this->assertEquals(10, $resultado['resumen']['pagado']);
        $this->assertEquals(5, $resultado['resumen']['a_cuenta']);
        $this->getJson('/api/v1/cocina/reportes/ventas?desde=2026-12-08&hasta=2026-12-07')->assertUnprocessable();
    }

    public function test_exportacion_y_totales_incluyen_todos_los_dias_no_solo_la_pagina(): void
    {
        for ($dia = 1; $dia <= 12; $dia++) {
            $this->ventaReporte(sprintf('2026-12-%02d 12:00:00', $dia), 2);
        }
        $pagina = $this->getJson('/api/v1/cocina/reportes/ventas?desde=2026-12-01&hasta=2026-12-12')->assertOk()->json();
        $this->assertCount(10, $pagina['data']);
        $this->assertEquals(12, $pagina['total']);
        $this->assertEquals(24, $pagina['resumen']['total']);
        $exportacion = $this->getJson('/api/v1/cocina/reportes/ventas?desde=2026-12-01&hasta=2026-12-12&exportar=1')->assertOk()->json();
        $this->assertCount(12, $exportacion['data']);
        $this->assertEquals(24, $exportacion['resumen']['total']);
    }

    public function test_compras_incluyen_registro_y_recarga_con_costos_historicos_pero_no_ventas(): void
    {
        $id = $this->producto();
        DB::table('cocina_movimientos_propios')->update(['created_at' => '2026-11-30 12:00:00']);
        $this->postJson('/api/v1/cocina/inventario/'.$id.'/stock', ['solicitud_id' => (string) Str::uuid(), 'cantidad' => 3, 'precio_compra' => 4, 'precio_venta' => 7])->assertOk();
        DB::table('cocina_movimientos_propios')->where('tipo', 'recarga')->update(['created_at' => '2026-12-07 12:00:00']);
        $this->postJson('/api/v1/cocina/ventas-propias', ['solicitud_id' => (string) Str::uuid(), 'a_cuenta' => false, 'metodo' => 'QR', 'detalles' => [['producto_id' => $id, 'cantidad' => 1, 'precio_unitario' => 7]]])->assertCreated();
        $reporte = $this->getJson('/api/v1/cocina/reportes/compras?desde=2026-11-01&hasta=2026-12-31&exportar=1')->assertOk()->json();
        $this->assertCount(2, $reporte['data']);
        $this->assertEquals(13, $reporte['resumen']['cantidad']);
        $this->assertEquals(32, $reporte['resumen']['total']);
        $recarga = $this->getJson('/api/v1/cocina/reportes/compras?desde=2026-12-07&hasta=2026-12-07')->assertOk()->json();
        $this->assertCount(1, $recarga['data']);
        $this->assertEquals('recarga', $recarga['data'][0]['tipo']);
        $this->assertEquals(12, $recarga['resumen']['total']);
    }
}
