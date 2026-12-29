<?php

namespace Tests\Feature;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Http\Middleware\RegistrarAuditoriaAccion;
use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FarmaciaAlmacenVencimientoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
        $this->actingAs(new GenericUser(['id' => 'usuario-qa']));

        $db = DB::connection('usuarios');
        foreach ([
            'sucursales_inventario (id bigint primary key, nombre text, activo boolean)',
            'almacenes_inventario (id bigint primary key, sucursal_id bigint, nombre text, activo boolean)',
            'tipos_inventario (id bigint primary key, tipo_base text, activo boolean)',
            'productos_base (id bigint primary key, tipo_id bigint, nombre text, estado text)',
            'unidades_inventario (id bigint primary key, nombre text)',
            'items_inventario (id bigint primary key, producto_base_id bigint, unidad_id bigint, nombre_comercial text, marca text, clave text, codigo_barras text, estado text, descripcion text, presentacion text, precio_1 numeric(18,2), precio_2 numeric(18,2))',
            'clasificaciones_inventario (id uuid primary key, nombre text)',
            'medicamento_componentes (item_id bigint, posicion smallint, familia_id uuid, componente varchar(150), concentracion varchar(40), unidad_concentracion varchar(40), primary key (item_id, posicion))',
            'lotes_items (id bigint primary key, item_id bigint, vencimiento date)',
            'existencias_lote (id bigserial primary key, almacen_id bigint, lote_id bigint, cantidad numeric(18,3))',
        ] as $tabla) {
            $db->statement('CREATE TABLE '.$tabla);
        }

        $db->table('sucursales_inventario')->insert(['id' => 1, 'nombre' => 'HOSPITAL', 'activo' => true]);
        $db->table('almacenes_inventario')->insert(['id' => 1, 'sucursal_id' => 1, 'nombre' => 'INSUMOS', 'activo' => true]);
        $db->table('tipos_inventario')->insert(['id' => 1, 'tipo_base' => 'INSUMO', 'activo' => true]);
        $db->table('productos_base')->insert(['id' => 1, 'tipo_id' => 1, 'estado' => 'ACTIVO']);
        $db->table('unidades_inventario')->insert(['id' => 1, 'nombre' => 'UNIDAD']);
        $db->table('items_inventario')->insert(['id' => 1, 'producto_base_id' => 1, 'unidad_id' => 1, 'nombre_comercial' => 'INSUMO QA', 'marca' => 'MARCA QA', 'clave' => 'INS-1', 'codigo_barras' => null, 'estado' => 'ACTIVO']);
        $db->table('lotes_items')->insert([
            ['id' => 1, 'item_id' => 1, 'vencimiento' => '2027-01-01'],
            ['id' => 2, 'item_id' => 1, 'vencimiento' => '2026-02-01'],
            ['id' => 3, 'item_id' => 1, 'vencimiento' => '2025-01-01'],
        ]);
        $db->table('existencias_lote')->insert([
            ['almacen_id' => 1, 'lote_id' => 1, 'cantidad' => 5],
            ['almacen_id' => 1, 'lote_id' => 2, 'cantidad' => 2],
            ['almacen_id' => 1, 'lote_id' => 3, 'cantidad' => 0],
        ]);

        $acceso = $this->mock(AccesoCompartido::class);
        $acceso->shouldReceive('esAdministrador')->once()->with('usuario-qa')->andReturnTrue();
        $acceso->shouldReceive('conexion')->once()->andReturn($db);
    }

    public function test_devuelve_el_vencimiento_mas_cercano_entre_lotes_con_existencia(): void
    {
        $this->getJson('/api/v1/farmacia/almacen/existencias?sucursal_id=1&almacenes%5B0%5D=1')
            ->assertOk()
            ->assertJsonPath('data.0.fechaVencimiento', '2026-02-01')
            ->assertJsonPath('data.0.disponible', 7);
    }

    public function test_incluye_el_detalle_del_producto_y_las_concentraciones_en_su_orden(): void
    {
        $db = DB::connection('usuarios');
        $db->table('productos_base')->where('id', 1)->update(['nombre' => 'Generico QA']);
        $db->table('items_inventario')->where('id', 1)->update(['descripcion' => 'Descripcion QA', 'presentacion' => 'Caja', 'precio_1' => 12.50, 'precio_2' => 10]);
        $familia = '11111111-1111-4111-8111-111111111111';
        $db->table('clasificaciones_inventario')->insert(['id' => $familia, 'nombre' => 'Familia QA']);
        $db->table('medicamento_componentes')->insert([
            ['item_id' => 1, 'posicion' => 2, 'familia_id' => $familia, 'componente' => 'Principio QA', 'concentracion' => '250', 'unidad_concentracion' => 'mg'],
            ['item_id' => 1, 'posicion' => 1, 'familia_id' => $familia, 'componente' => 'Principio QA', 'concentracion' => '500', 'unidad_concentracion' => 'mg'],
        ]);

        $this->getJson('/api/v1/farmacia/almacen/existencias?sucursal_id=1&almacenes%5B0%5D=1')
            ->assertOk()
            ->assertJsonPath('data.0.detalle.generico', 'Generico QA')
            ->assertJsonPath('data.0.detalle.descripcion', 'Descripcion QA')
            ->assertJsonPath('data.0.detalle.presentacion', 'Caja')
            ->assertJsonPath('data.0.detalle.precio_1', '12.50')
            ->assertJsonCount(2, 'data.0.concentraciones')
            ->assertJsonPath('data.0.concentraciones.0.componente', 'Principio QA')
            ->assertJsonPath('data.0.concentraciones.0.concentracion', '500')
            ->assertJsonPath('data.0.concentraciones.1.concentracion', '250');
    }
}
