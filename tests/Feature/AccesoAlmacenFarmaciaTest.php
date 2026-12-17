<?php

namespace Tests\Feature;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Flows\Usuarios\Services\RegistrarAccionAuditoria;
use App\Http\Middleware\RegistrarAuditoriaAccion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AccesoAlmacenFarmaciaTest extends TestCase
{
    private const SISTEMA = '11111111-1111-4111-8111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(RegistrarAuditoriaAccion::class);
        $this->mock(RegistrarAccionAuditoria::class, fn ($mock) => $mock->shouldReceive('registrar')->andReturnNull());
        $db = DB::connection('usuarios');
        foreach ([
            'usuarios_sistema (id uuid primary key, tipo_usuario text, usuario text unique, password text, nombres text, apellidos text, ci text, correo text, rol text, estado text, sucursal text, almacenes json, cajas json, created_at timestamp, updated_at timestamp)',
            'roles (id uuid primary key, codigo text unique, nombre text, descripcion text, activo boolean, created_at timestamp, updated_at timestamp)',
            'sistemas (id uuid primary key, codigo text, nombre text, activo boolean)',
            'permisos (id uuid primary key, sistema_id uuid, codigo text, activo boolean)',
            'rol_sistema (rol_id uuid, sistema_id uuid, primary key (rol_id, sistema_id))',
            'rol_usuario (usuario_id uuid, rol_id uuid, primary key (usuario_id, rol_id))',
            'permiso_rol (rol_id uuid, permiso_id uuid)',
            'sucursal_usuario (usuario_id uuid, sucursal_id bigint)',
            'almacen_usuario (usuario_id uuid, almacen_id bigint)',
            'sucursales_inventario (id bigint primary key, nombre text, activo boolean)',
            'almacenes_inventario (id bigint primary key, sucursal_id bigint, nombre text, activo boolean, tipos_item jsonb)',
            'lotes_items (id bigint primary key, item_id bigint, vencimiento date)',
            'existencias_lote (id bigint primary key, lote_id bigint, almacen_id bigint, cantidad numeric(18,3))',
            'tipos_inventario (id uuid primary key, tipo_base text, activo boolean)',
            'productos_base (id bigint primary key, tipo_id uuid, nombre text, estado text)',
            'unidades_inventario (id uuid primary key, nombre text, clave text, activo boolean, created_at timestamp, updated_at timestamp)',
            'clasificaciones_inventario (id uuid primary key, nombre text unique, clave text, activo boolean, created_at timestamp, updated_at timestamp)',
            'items_inventario (id bigint primary key, producto_base_id bigint, unidad_id uuid, nombre_comercial text, marca text, clave text, codigo_barras text, presentacion text, descripcion text, precio_1 numeric(18,2), precio_2 numeric(18,2), estado text)',
            'item_almacen_ubicaciones (item_id bigint, almacen_id bigint, repisa_id bigint, ubicacion text)',
            'medicamento_componentes (item_id bigint, posicion integer, familia_id uuid, concentracion text, unidad_concentracion text)',
        ] as $tabla) {
            $db->statement('CREATE TABLE '.$tabla);
        }
    }

    private function prepararFarmacia(): void
    {
        $db = DB::connection('usuarios');
        $db->table('sistemas')->insert(['id' => self::SISTEMA, 'codigo' => 'CLINICO', 'nombre' => 'Clinico', 'activo' => true]);
        $db->table('sucursales_inventario')->insert([['id' => 1, 'nombre' => 'HOSPITAL', 'activo' => true], ['id' => 2, 'nombre' => 'OTRA SUCURSAL', 'activo' => true]]);
        $db->table('almacenes_inventario')->insert([
            ['id' => 1, 'sucursal_id' => 1, 'nombre' => 'FARMACIA', 'activo' => true, 'tipos_item' => '["Productos"]'],
            ['id' => 2, 'sucursal_id' => 1, 'nombre' => 'OTRO ALMACEN', 'activo' => true, 'tipos_item' => '["Productos"]'],
            ['id' => 3, 'sucursal_id' => 2, 'nombre' => 'FARMACIA', 'activo' => true, 'tipos_item' => '["Productos"]'],
        ]);
    }

    private function crearUsuario(): object
    {
        $this->artisan('usuarios:crear-farmacia', ['--password' => '12345678', '--no-interaction' => true])->assertSuccessful();

        return DB::connection('usuarios')->table('usuarios_sistema')->where('usuario', 'farmacia')->first();
    }

    private function token(): string
    {
        $this->crearUsuario();
        $respuesta = $this->postJson('/api/login', ['usuario' => 'farmacia', 'password' => '12345678'])->assertOk()
            ->assertJsonPath('usuario.accesoLimitado', 'almacen_farmacia');

        return $respuesta->json('token');
    }

    public function test_crea_una_cuenta_sin_administracion_asociada_solo_a_farmacia(): void
    {
        $this->prepararFarmacia();
        $usuario = $this->crearUsuario();
        $this->assertTrue(Hash::check('12345678', $usuario->password));
        $this->assertFalse(app(AccesoCompartido::class)->esAdministrador($usuario->id));
        $this->assertDatabaseHas('almacen_usuario', ['usuario_id' => $usuario->id, 'almacen_id' => 1], 'usuarios');
        $this->assertDatabaseCount('almacen_usuario', 1, 'usuarios');
        $this->assertDatabaseCount('sucursal_usuario', 1, 'usuarios');
        $this->assertDatabaseCount('permiso_rol', 0, 'usuarios');
        $this->assertDatabaseHas('rol_sistema', ['sistema_id' => self::SISTEMA], 'usuarios');
    }

    public function test_permite_consultar_solo_su_almacen_y_las_opciones_de_registro(): void
    {
        $this->prepararFarmacia();
        $token = $this->token();
        $this->withToken($token)->getJson('/api/farmacia/tomi/sucursales')->assertOk()->assertJsonCount(1, 'data');
        $this->withToken($token)->getJson('/api/farmacia/tomi/sucursales/1')->assertOk()->assertJsonCount(1, 'data.almacenes')->assertJsonPath('data.almacenes.0.id', 1);
        $this->withToken($token)->getJson('/api/farmacia/tomi/sucursales/2')->assertNotFound();
        $this->withToken($token)->getJson('/api/v1/farmacia/almacen/existencias?sucursal_id=1&almacenes[]=1')->assertOk();
        $this->withToken($token)->getJson('/api/v1/farmacia/medicamentos/opciones')->assertOk()->assertJsonCount(1, 'almacenes')->assertJsonPath('almacenes.0.id', 1);
    }

    public function test_impide_consultar_o_registrar_en_otro_almacen_aunque_se_manipule_la_peticion(): void
    {
        $this->prepararFarmacia();
        $token = $this->token();
        $this->withToken($token)->getJson('/api/v1/farmacia/almacen/existencias?sucursal_id=1&almacenes[]=2')->assertForbidden();
        $this->withToken($token)->getJson('/api/v1/farmacia/almacen/existencias?sucursal_id=1&almacenes[]=1&almacenes[]=2')->assertForbidden();
        $this->withToken($token)->postJson('/api/v1/farmacia/medicamentos', ['almacen' => 2])->assertForbidden();
        $this->withToken($token)->postJson('/api/v1/farmacia/medicamentos', ['almacen' => 1])->assertUnprocessable()->assertJsonValidationErrors('nombre');
    }

    public function test_bloquea_los_demas_modulos_y_operaciones_de_configuracion(): void
    {
        $this->prepararFarmacia();
        $token = $this->token();
        foreach (['/api/v1/usuarios', '/api/citas', '/api/v1/farmacia/reportes/ventas', '/api/v1/farmacia/descargos/historicos', '/api/farmacia/tomi/estado', '/api/v1/farmacia/productos'] as $ruta) {
            $this->withToken($token)->getJson($ruta)->assertForbidden();
        }
        $this->withToken($token)->putJson('/api/farmacia/tomi/sucursales/1', [])->assertForbidden();
        $this->withToken($token)->postJson('/api/v1/farmacia/medicamentos/catalogos/familias', ['nombre' => 'Familia QA'])->assertCreated();
    }

    public function test_no_sobrescribe_una_cuenta_existente(): void
    {
        $this->prepararFarmacia();
        $usuario = $this->crearUsuario();
        $this->artisan('usuarios:crear-farmacia', ['--password' => 'otra-clave', '--no-interaction' => true])->assertFailed();
        $this->assertDatabaseHas('usuarios_sistema', ['id' => $usuario->id, 'password' => $usuario->password], 'usuarios');
        $this->assertDatabaseCount('usuarios_sistema', 1, 'usuarios');
    }

    public function test_no_crea_usuarios_si_falta_el_almacen_o_la_contrasena(): void
    {
        $this->prepararFarmacia();
        $this->artisan('usuarios:crear-farmacia', ['--no-interaction' => true])->assertFailed();
        DB::connection('usuarios')->table('almacenes_inventario')->where('id', 1)->update(['activo' => false]);
        $this->artisan('usuarios:crear-farmacia', ['--password' => '12345678', '--no-interaction' => true])->assertFailed();
        $this->assertDatabaseCount('usuarios_sistema', 0, 'usuarios');
        $this->assertDatabaseCount('roles', 0, 'usuarios');
    }

    public function test_restringe_la_cuenta_existente_sin_cambiar_su_identificador_ni_otros_usuarios(): void
    {
        $this->prepararFarmacia();
        $usuario = $this->crearUsuario();
        $db = DB::connection('usuarios');
        $admin = '22222222-2222-4222-8222-222222222222';
        $otro = '33333333-3333-4333-8333-333333333333';
        $db->table('roles')->insert(['id' => $admin, 'codigo' => 'ADMINISTRADOR', 'nombre' => 'Administrador', 'activo' => true]);
        $db->table('usuarios_sistema')->insert(['id' => $otro, 'usuario' => 'otro-administrador', 'password' => 'hash-original']);
        $db->table('rol_usuario')->insert([['usuario_id' => $usuario->id, 'rol_id' => $admin], ['usuario_id' => $otro, 'rol_id' => $admin]]);
        $db->table('almacen_usuario')->insert(['usuario_id' => $usuario->id, 'almacen_id' => 2]);
        $db->table('almacenes_inventario')->where('id', 1)->update(['nombre' => 'ALMACEN DE FARMACIA']);

        $this->artisan('usuarios:crear-farmacia', ['--password' => '12345678', '--actualizar-existente' => true, '--no-interaction' => true])->assertSuccessful();

        $this->assertDatabaseHas('usuarios_sistema', ['id' => $usuario->id, 'usuario' => 'farmacia'], 'usuarios');
        $this->assertDatabaseHas('usuarios_sistema', ['id' => $otro, 'password' => 'hash-original'], 'usuarios');
        $this->assertDatabaseHas('rol_usuario', ['usuario_id' => $otro, 'rol_id' => $admin], 'usuarios');
        $this->assertDatabaseMissing('rol_usuario', ['usuario_id' => $usuario->id, 'rol_id' => $admin], 'usuarios');
        $this->assertDatabaseMissing('almacen_usuario', ['usuario_id' => $usuario->id, 'almacen_id' => 2], 'usuarios');
        $this->assertFalse(app(AccesoCompartido::class)->esAdministrador($usuario->id));
        $cuenta = $db->table('usuarios_sistema')->where('id', $usuario->id)->first();
        $this->assertTrue(Hash::check('12345678', $cuenta->password));
    }
}
