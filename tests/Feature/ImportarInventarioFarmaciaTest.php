<?php

namespace Tests\Feature;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Flows\Farmacia\LeerInventarioFarmacia;
use App\Flows\Farmacia\PrepararMedicamentoExcel;
use App\Flows\Farmacia\RegistrarMedicamento;
use App\Http\Middleware\RegistrarAuditoriaAccion;
use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use ZipArchive;

class ImportarInventarioFarmaciaTest extends TestCase
{
    private const USUARIO = '11111111-1111-4111-8111-111111111111';

    /** @return array<string, string> */
    private function fila(): array
    {
        return ['B' => '30', 'D' => 'BACTICEL FORTE', 'F' => 'TRIMETROPINA-SULFAMETOXAZOL',
            'H' => 'ANTIBIOTICO', 'I' => 'BAGO', 'J' => 'AFFX', 'K' => '12/30', 'M' => 'COMPRIMIDO', 'N' => '160-800', 'O' => 'MG'];
    }

    private function prepararRegistro(): void
    {
        $db = DB::connection('usuarios');
        foreach ([
            'usuarios_sistema (id uuid primary key, usuario text, estado text, tipo_usuario text)',
            'sucursales_inventario (id bigint primary key, nombre text, activo boolean)',
            'almacenes_inventario (id bigint primary key, sucursal_id bigint, nombre text, activo boolean, tipos_item jsonb)',
            'tipos_inventario (id uuid primary key, nombre text, tipo_base text, activo boolean)',
            'unidades_inventario (id uuid primary key, nombre varchar(100) unique, clave text unique, activo boolean, created_at timestamp, updated_at timestamp)',
            'clasificaciones_inventario (id uuid primary key, nombre varchar(100) unique, clave text unique, activo boolean, created_at timestamp, updated_at timestamp)',
            'productos_base (id bigserial primary key, clave text unique, nombre text, tipo_id uuid, clasificacion_id uuid, estado text, created_at timestamp, updated_at timestamp)',
            'items_inventario (id bigserial primary key, producto_base_id bigint, nombre_comercial text, marca text, presentacion text, clave text, descripcion text, unidad_id uuid, codigo_barras text unique, precio_1 numeric(12,2) not null, precio_2 numeric(12,2) not null, precio_3 numeric(12,2) not null, estado text, created_at timestamp, updated_at timestamp, unique(producto_base_id, clave))',
            'medicamento_componentes (item_id bigint, posicion smallint, familia_id uuid, componente text, concentracion text, unidad_concentracion text, primary key(item_id, posicion))',
            'lotes_items (id bigserial primary key, item_id bigint, numero text not null, clave text not null, vencimiento date, precio_1 numeric(12,2) not null, precio_2 numeric(12,2) not null, precio_3 numeric(12,2) not null, created_at timestamp, updated_at timestamp, unique(item_id, clave))',
            'existencias_lote (id bigserial primary key, lote_id bigint, almacen_id bigint, cantidad numeric(18,3), fecha_ingreso date, costo_unitario numeric, created_at timestamp, updated_at timestamp)',
            'ingresos_stock (id bigserial primary key, solicitud_id uuid unique, huella text, fecha date, proveedor text, almacen_id bigint, almacen_nombre text, usuario_id uuid, total numeric, created_at timestamp, updated_at timestamp)',
            'detalles_ingreso_stock (id bigserial primary key, ingreso_id bigint, lote_id bigint, cantidad numeric, subtotal numeric, costo_unitario numeric, datos jsonb, created_at timestamp, updated_at timestamp)',
        ] as $tabla) {
            $db->statement('CREATE TABLE '.$tabla);
        }
        (require database_path('migrations/2026_12_19_110238_permitir_precios_pendientes_en_inventario_compartido.php'))->up();
        (require database_path('migrations/2026_12_19_112957_permitir_lotes_sin_identificacion_en_inventario_compartido.php'))->up();
        (require database_path('migrations/2026_12_22_082231_crear_ajustes_existencias_farmacia.php'))->up();
        $db->table('usuarios_sistema')->insert(['id' => self::USUARIO, 'usuario' => 'farmacia', 'estado' => 'ACTIVO', 'tipo_usuario' => 'EMPRESA']);
        $db->table('sucursales_inventario')->insert(['id' => 1, 'nombre' => 'HOSPITAL', 'activo' => true]);
        $db->table('almacenes_inventario')->insert(['id' => 1, 'sucursal_id' => 1, 'nombre' => 'FARMACIA', 'activo' => true, 'tipos_item' => '["Productos"]']);
        $db->table('tipos_inventario')->insert(['id' => (string) Str::uuid(), 'nombre' => 'MEDICAMENTOS', 'tipo_base' => 'PRODUCTO', 'activo' => true]);
        $acceso = $this->mock(AccesoCompartido::class);
        $acceso->shouldReceive('conexion')->andReturn($db);
        $acceso->shouldReceive('esAdministrador', 'permitido')->andReturnTrue();
        $acceso->shouldReceive('almacenesPermitidos')->andReturn([1]);
        $this->withoutMiddleware([VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
        $this->actingAs(new GenericUser(['id' => self::USUARIO]));
    }

    /** @return array<string, mixed> */
    private function datosRegistro(): array
    {
        $db = DB::connection('usuarios');
        $presentacion = (string) Str::uuid();
        $familia = (string) Str::uuid();
        $db->table('unidades_inventario')->insert(['id' => $presentacion, 'nombre' => 'COMPRIMIDO', 'activo' => true]);
        $db->table('clasificaciones_inventario')->insert(['id' => $familia, 'nombre' => 'ANTIBIOTICO', 'activo' => true]);
        $datos = app(PrepararMedicamentoExcel::class)->preparar($this->fila(), 1);
        $datos['presentacion'] = $presentacion;
        $datos['solicitud'] = (string) Str::uuid();
        foreach ($datos['componentes'] as &$componente) {
            $componente['familia'] = $familia;
        }

        return $datos;
    }

    public function test_separa_componentes_y_conserva_fracciones_y_unidades_compuestas(): void
    {
        $fila = $this->fila();
        $fila['N'] = '40/5-20/5';
        $fila['O'] = 'MG/ML-MG/ML';
        $datos = app(PrepararMedicamentoExcel::class)->preparar($fila, 1);
        $this->assertSame([
            ['componente' => 'TRIMETROPINA', 'valor' => '40/5', 'unidad' => 'MG/ML'],
            ['componente' => 'SULFAMETOXAZOL', 'valor' => '20/5', 'unidad' => 'MG/ML'],
        ], $datos['componentes']);
        $this->assertSame('2030-12-31', $datos['lotes'][0]['vence']);
        $this->assertNull($datos['lotes'][0]['venta1']);
    }

    public function test_separa_varios_lotes_con_sus_cantidades_y_vencimientos(): void
    {
        $fila = $this->fila();
        $fila['B'] = "60\n12";
        $fila['J'] = "E25AV3F\nLH24ARVE";
        $fila['K'] = "05/28\n07/27";
        $datos = app(PrepararMedicamentoExcel::class)->preparar($fila, 1);
        $this->assertSame([60, 12], array_column($datos['lotes'], 'cantidad'));
        $this->assertSame(['2028-05-31', '2027-07-31'], array_column($datos['lotes'], 'vence'));
    }

    public function test_no_inventa_concentraciones_si_faltan_valores_para_componentes(): void
    {
        $fila = $this->fila();
        $fila['N'] = '160';
        $this->expectExceptionMessage('No coinciden componentes, concentraciones y unidades.');
        app(PrepararMedicamentoExcel::class)->preparar($fila, 1);
    }

    public function test_no_inventa_lote_para_las_existencias_sin_identificar(): void
    {
        $fila = $this->fila();
        $fila['J'] = 'S/L';
        $fila['K'] = 'S/F';
        $fila['R'] = 'S/N';

        $datos = app(PrepararMedicamentoExcel::class)->preparar($fila, 1);

        $this->assertNull($datos['barras']);
        $this->assertNull($datos['lotes'][0]['lote']);
        $this->assertNull($datos['lotes'][0]['vence']);
    }

    public function test_rechaza_fechas_inexistentes_sin_normalizarlas_a_otro_mes(): void
    {
        $fila = $this->fila();
        $fila['K'] = '31/6/2027';
        $this->expectException(RuntimeException::class);
        app(PrepararMedicamentoExcel::class)->preparar($fila, 1);
    }

    public function test_lee_la_fraccion_visible_cuando_excel_la_guarda_como_fecha(): void
    {
        $ruta = tempnam(sys_get_temp_dir(), 'farmacia-fraccion-');
        $this->beforeApplicationDestroyed(fn () => is_file($ruta) ? unlink($ruta) : null);
        $zip = new ZipArchive;
        $zip->open($ruta, ZipArchive::OVERWRITE);
        $zip->addFromString('xl/styles.xml', '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts><numFmt numFmtId="166" formatCode="d/m"/></numFmts><cellXfs><xf numFmtId="0"/><xf numFmtId="166"/></cellXfs></styleSheet>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="B1" t="inlineStr"><is><t>Cantidad</t></is></c><c r="F1" t="inlineStr"><is><t>Generico</t></is></c><c r="J1" t="inlineStr"><is><t>Lote</t></is></c></row><row r="2"><c r="D2" t="inlineStr"><is><t>MEDICAMENTO</t></is></c><c r="N2" s="1"><v>46147</v></c></row></sheetData></worksheet>');
        $zip->close();

        $filas = iterator_to_array(app(LeerInventarioFarmacia::class)->filas($ruta));

        $this->assertSame('5/5', $filas[2]['N']);
    }

    public function test_convierte_el_serial_de_vencimiento_al_fin_del_mes(): void
    {
        $fila = $this->fila();
        $fila['K'] = '46600';

        $datos = app(PrepararMedicamentoExcel::class)->preparar($fila, 1);

        $this->assertSame('2027-08-31', $datos['lotes'][0]['vence']);
    }

    public function test_conserva_un_precio_cero_explicito_como_distinto_de_precio_pendiente(): void
    {
        $this->prepararRegistro();
        $datos = $this->datosRegistro();
        $datos['lotes'][0]['venta1'] = 0;

        $this->postJson('/api/v1/farmacia/medicamentos', $datos)->assertCreated();

        $this->assertDatabaseHas('items_inventario', ['precio_1' => 0, 'precio_2' => null], 'usuarios');
        $this->assertDatabaseHas('lotes_items', ['precio_1' => 0, 'precio_2' => null], 'usuarios');
    }

    public function test_registro_del_formulario_guarda_componentes_y_precios_nulos_sin_duplicar_reintentos(): void
    {
        $this->prepararRegistro();
        $datos = $this->datosRegistro();
        $id = $this->postJson('/api/v1/farmacia/medicamentos', $datos)->assertCreated()->json('ingreso_id');
        $this->postJson('/api/v1/farmacia/medicamentos', $datos)->assertCreated()->assertJsonPath('ingreso_id', $id);
        $this->assertDatabaseCount('items_inventario', 1, 'usuarios');
        $this->assertDatabaseHas('items_inventario', ['precio_1' => null, 'precio_2' => null, 'precio_3' => null, 'descripcion' => null], 'usuarios');
        $this->assertDatabaseHas('medicamento_componentes', ['posicion' => 1, 'componente' => 'TRIMETROPINA', 'concentracion' => '160'], 'usuarios');
        $this->assertDatabaseHas('medicamento_componentes', ['posicion' => 2, 'componente' => 'SULFAMETOXAZOL', 'concentracion' => '800'], 'usuarios');
        $this->assertDatabaseHas('existencias_lote', ['almacen_id' => 1, 'cantidad' => 30], 'usuarios');
        $this->assertDatabaseHas('lotes_items', ['numero' => 'AFFX', 'precio_1' => null], 'usuarios');
        $this->assertDatabaseCount('ingresos_stock', 1, 'usuarios');
    }

    public function test_registra_sin_codigo_de_barras_ni_segundo_precio_conservando_el_precio_principal(): void
    {
        $this->prepararRegistro();
        $datos = $this->datosRegistro();
        unset($datos['barras'], $datos['lotes'][0]['venta2']);
        $datos['lotes'][0]['venta1'] = '12.50';

        $this->postJson('/api/v1/farmacia/medicamentos', $datos)->assertCreated();

        $this->assertDatabaseHas('items_inventario', ['codigo_barras' => null, 'precio_1' => '12.50', 'precio_2' => null], 'usuarios');
        $this->assertDatabaseHas('lotes_items', ['precio_1' => '12.50', 'precio_2' => null], 'usuarios');
        $this->assertDatabaseCount('ingresos_stock', 1, 'usuarios');
    }

    public function test_un_segundo_lote_invalido_revierte_el_registro_completo(): void
    {
        $this->prepararRegistro();
        $datos = $this->datosRegistro();
        $datos['lotes'][] = [...$datos['lotes'][0], 'almacen' => 99, 'lote' => 'OTRO'];
        $this->postJson('/api/v1/farmacia/medicamentos', $datos)->assertForbidden();
        $this->assertDatabaseCount('items_inventario', 0, 'usuarios');
        $this->assertDatabaseCount('existencias_lote', 0, 'usuarios');
    }

    public function test_importacion_previsualiza_y_registra_solo_filas_validas_sin_duplicarlas(): void
    {
        $this->prepararRegistro();
        $ruta = tempnam(sys_get_temp_dir(), 'farmacia-test-');
        $this->beforeApplicationDestroyed(fn () => is_file($ruta) ? unlink($ruta) : null);
        $zip = new ZipArchive;
        $zip->open($ruta, ZipArchive::OVERWRITE);
        $filas = [1 => ['B' => 'Cantidad', 'F' => 'Generico', 'J' => 'Lote'], 2 => [...$this->fila(), 'J' => '', 'K' => '', 'R' => 'S/N'], 3 => [...$this->fila(), 'D' => 'PENDIENTE', 'N' => '160']];
        $xml = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ($filas as $numero => $valores) {
            $xml .= '<row r="'.$numero.'">';
            foreach ($valores as $columna => $valor) {
                $xml .= '<c r="'.$columna.$numero.'" t="inlineStr"><is><t>'.htmlspecialchars($valor, ENT_XML1).'</t></is></c>';
            }
            $xml .= '</row>';
        }
        $zip->addFromString('xl/worksheets/sheet1.xml', $xml.'</sheetData></worksheet>');
        $zip->close();
        $this->artisan('farmacia:importar-inventario', ['archivo' => $ruta])->expectsOutputToContain('preparado: 1')->expectsOutputToContain('pendiente: 1')->assertSuccessful();
        $this->assertDatabaseCount('items_inventario', 0, 'usuarios');
        $this->assertDatabaseCount('unidades_inventario', 0, 'usuarios');
        $this->artisan('farmacia:importar-inventario', ['archivo' => $ruta, '--registrar' => true])->expectsOutputToContain('registrado: 1')->assertSuccessful();
        $this->assertDatabaseHas('lotes_items', ['numero' => null, 'clave' => null, 'vencimiento' => null], 'usuarios');
        $this->assertDatabaseHas('items_inventario', ['codigo_barras' => null], 'usuarios');
        DB::connection('usuarios')->table('items_inventario')->update(['codigo_barras' => 'S/N']);
        $this->artisan('farmacia:importar-inventario', ['archivo' => $ruta, '--registrar' => true])->expectsOutputToContain('existente: 1')->assertSuccessful();
        $this->assertDatabaseHas('items_inventario', ['codigo_barras' => null], 'usuarios');
        $this->assertDatabaseCount('items_inventario', 1, 'usuarios');
        $this->assertDatabaseCount('medicamento_componentes', 2, 'usuarios');
        $this->assertDatabaseCount('ingresos_stock', 1, 'usuarios');
    }

    public function test_registra_y_reintenta_lotes_sin_identificacion_sin_juntar_sus_existencias(): void
    {
        $this->prepararRegistro();
        $datos = $this->datosRegistro();
        $datos['barras'] = 'S/N';
        $datos['lotes'][0]['lote'] = 'S/L';
        $datos['lotes'][0]['vence'] = 'S/F';
        $datos['lotes'][] = ['almacen' => 1, 'cantidad' => 12];

        $id = $this->postJson('/api/v1/farmacia/medicamentos', $datos)->assertCreated()->json('ingreso_id');
        $this->postJson('/api/v1/farmacia/medicamentos', $datos)->assertCreated()->assertJsonPath('ingreso_id', $id);

        $this->assertDatabaseCount('lotes_items', 2, 'usuarios');
        $this->assertDatabaseCount('existencias_lote', 2, 'usuarios');
        $this->assertDatabaseHas('lotes_items', ['numero' => null, 'clave' => null, 'vencimiento' => null], 'usuarios');
        $this->assertDatabaseHas('existencias_lote', ['cantidad' => 30], 'usuarios');
        $this->assertDatabaseHas('existencias_lote', ['cantidad' => 12], 'usuarios');
        $this->assertDatabaseHas('items_inventario', ['codigo_barras' => null], 'usuarios');
    }

    public function test_conserva_la_fecha_y_el_codigo_cuando_solo_falta_el_numero_de_lote(): void
    {
        $this->prepararRegistro();
        $datos = $this->datosRegistro();
        $datos['barras'] = '7770102000002';
        $datos['lotes'][0]['lote'] = null;

        $this->postJson('/api/v1/farmacia/medicamentos', $datos)->assertCreated();

        $this->assertDatabaseHas('items_inventario', ['codigo_barras' => '7770102000002'], 'usuarios');
        $this->assertDatabaseHas('lotes_items', ['numero' => null, 'vencimiento' => '2030-12-31'], 'usuarios');
    }

    public function test_rechaza_un_vencimiento_escrito_invalido_aunque_el_campo_sea_opcional(): void
    {
        $this->prepararRegistro();
        $datos = $this->datosRegistro();
        $datos['lotes'][0]['vence'] = '2027-06-31';

        $this->postJson('/api/v1/farmacia/medicamentos', $datos)->assertUnprocessable()
            ->assertJsonValidationErrors('lotes.0.vence');

        $this->assertDatabaseCount('items_inventario', 0, 'usuarios');
        $this->assertDatabaseCount('existencias_lote', 0, 'usuarios');
    }

    public function test_agrupa_un_lote_nuevo_sin_duplicar_el_item_ni_modificar_el_stock_previo(): void
    {
        $this->prepararRegistro();
        $datos = $this->datosRegistro();
        $this->postJson('/api/v1/farmacia/medicamentos', $datos)->assertCreated();
        $db = DB::connection('usuarios');
        $itemId = $db->table('items_inventario')->value('id');
        $db->table('items_inventario')->where('id', $itemId)->update(['precio_1' => 25]);
        $datos['solicitud'] = (string) Str::uuid();
        $datos['lotes'][0]['lote'] = 'SEGUNDO';
        $datos['lotes'][0]['cantidad'] = 1;
        $registro = app(RegistrarMedicamento::class);

        $ingresoId = $registro->registrar($datos, self::USUARIO, [1], true);
        $this->assertSame($ingresoId, $registro->registrar($datos, self::USUARIO, [1], true));

        $this->assertDatabaseCount('items_inventario', 1, 'usuarios');
        $this->assertDatabaseCount('medicamento_componentes', 2, 'usuarios');
        $this->assertDatabaseCount('lotes_items', 2, 'usuarios');
        $this->assertDatabaseCount('ingresos_stock', 2, 'usuarios');
        $this->assertDatabaseHas('items_inventario', ['id' => $itemId, 'precio_1' => 25], 'usuarios');
        $this->assertDatabaseHas('existencias_lote', ['cantidad' => 30], 'usuarios');
        $this->assertDatabaseHas('existencias_lote', ['cantidad' => 1], 'usuarios');
        $this->assertDatabaseHas('lotes_items', ['item_id' => $itemId, 'numero' => 'SEGUNDO'], 'usuarios');
    }

    public function test_agrupacion_rechaza_un_lote_ya_existente_sin_sumar_cantidades(): void
    {
        $this->prepararRegistro();
        $datos = $this->datosRegistro();
        $this->postJson('/api/v1/farmacia/medicamentos', $datos)->assertCreated();
        $datos['solicitud'] = (string) Str::uuid();

        try {
            app(RegistrarMedicamento::class)->registrar($datos, self::USUARIO, [1], true);
            $this->fail('No se debe volver a ingresar el mismo lote con otra solicitud.');
        } catch (HttpException $error) {
            $this->assertSame(422, $error->getStatusCode());
            $this->assertStringContainsString('Ese lote ya está registrado', $error->getMessage());
        }

        $this->assertDatabaseCount('lotes_items', 1, 'usuarios');
        $this->assertDatabaseCount('ingresos_stock', 1, 'usuarios');
        $this->assertDatabaseHas('existencias_lote', ['cantidad' => 30], 'usuarios');
    }

    public function test_agrupacion_no_mezcla_medicamentos_con_componentes_distintos(): void
    {
        $this->prepararRegistro();
        $datos = $this->datosRegistro();
        $this->postJson('/api/v1/farmacia/medicamentos', $datos)->assertCreated();
        $datos['solicitud'] = (string) Str::uuid();
        $datos['lotes'][0]['lote'] = 'SEGUNDO';
        $datos['componentes'][0]['componente'] = 'OTRO COMPONENTE';

        try {
            app(RegistrarMedicamento::class)->registrar($datos, self::USUARIO, [1], true);
            $this->fail('No se deben mezclar componentes distintos.');
        } catch (HttpException $error) {
            $this->assertSame(422, $error->getStatusCode());
            $this->assertSame('La presentación existente tiene componentes diferentes.', $error->getMessage());
        }

        $this->assertDatabaseCount('items_inventario', 1, 'usuarios');
        $this->assertDatabaseCount('lotes_items', 1, 'usuarios');
        $this->assertDatabaseHas('existencias_lote', ['cantidad' => 30], 'usuarios');
    }

    public function test_corrige_lote_y_vencimiento_sin_alterar_existencias(): void
    {
        $this->prepararRegistro();
        $this->postJson('/api/v1/farmacia/medicamentos', $this->datosRegistro())->assertCreated();
        $db = DB::connection('usuarios');
        $ruta = '/api/v1/farmacia/medicamentos/'.$db->table('items_inventario')->value('id');
        $datos = $this->getJson($ruta)->assertOk()->json('data');
        $datos['existencias'][0]['lote'] = 'Nuevo-24';
        $datos['existencias'][0]['vencimiento'] = '2029-02-30';
        $this->putJson($ruta, $datos)->assertUnprocessable();
        $datos['existencias'][0]['vencimiento'] = '2029-02-17';
        $this->putJson($ruta, $datos)->assertOk();
        $this->getJson($ruta)->assertOk()->assertJsonPath('data.existencias.0.lote', 'Nuevo-24')->assertJsonPath('data.existencias.0.vencimiento', '2029-02-17');
        $this->assertDatabaseHas('lotes_items', ['clave' => 'NUEVO-24', 'numero' => 'Nuevo-24'], 'usuarios');
        $this->assertDatabaseHas('existencias_lote', ['cantidad' => 30], 'usuarios');
        $this->assertDatabaseCount('ajustes_existencias_farmacia', 0, 'usuarios');
        $this->putJson($ruta, $datos)->assertConflict();
    }

    public function test_edita_datos_y_precios_sin_cambiar_lotes_ni_existencias(): void
    {
        $this->prepararRegistro();
        $this->postJson('/api/v1/farmacia/medicamentos', $this->datosRegistro())->assertCreated();
        $id = DB::connection('usuarios')->table('items_inventario')->value('id');
        $ruta = '/api/v1/farmacia/medicamentos/'.$id;
        $datos = $this->getJson($ruta)->assertOk()->json('data');
        $datos['nombre'] = 'PRODUCTO EDITADO';
        $datos['laboratorio'] = 'FABRICANTE EDITADO';
        $datos['barras'] = null;
        $datos['venta1'] = '12.50';
        $datos['venta2'] = null;
        $this->putJson($ruta, $datos)->assertOk()->assertJsonPath('data.nombre', 'PRODUCTO EDITADO');
        $this->assertDatabaseHas('items_inventario', ['id' => $id, 'precio_1' => '12.50', 'precio_2' => null, 'codigo_barras' => null], 'usuarios');
        $this->assertDatabaseHas('lotes_items', ['numero' => 'AFFX', 'vencimiento' => '2030-12-31', 'precio_1' => '12.50'], 'usuarios');
        $this->assertDatabaseHas('existencias_lote', ['cantidad' => 30], 'usuarios');
        $this->assertDatabaseCount('items_inventario', 1, 'usuarios');
        $this->assertDatabaseCount('ingresos_stock', 1, 'usuarios');
        $this->assertDatabaseCount('medicamento_componentes', 2, 'usuarios');
        $this->putJson($ruta, $datos)->assertConflict();
    }

    public function test_edicion_rechaza_cambios_de_stock_y_acceso_a_otro_almacen(): void
    {
        $this->prepararRegistro();
        $this->postJson('/api/v1/farmacia/medicamentos', $this->datosRegistro())->assertCreated();
        $id = DB::connection('usuarios')->table('items_inventario')->value('id');
        $ruta = '/api/v1/farmacia/medicamentos/'.$id;
        $datos = $this->getJson($ruta)->assertOk()->json('data');
        $this->putJson($ruta, [...$datos, 'cantidad' => 100])->assertUnprocessable()->assertJsonValidationErrors('cantidad');
        DB::connection('usuarios')->table('existencias_lote')->update(['almacen_id' => 2]);
        $this->getJson($ruta)->assertForbidden();
        $this->putJson($ruta, $datos)->assertForbidden();
        $this->assertDatabaseHas('existencias_lote', ['cantidad' => 30], 'usuarios');
    }

    public function test_ajusta_cantidades_hacia_arriba_hacia_abajo_y_a_cero_con_historial(): void
    {
        $this->prepararRegistro();
        $this->postJson('/api/v1/farmacia/medicamentos', $this->datosRegistro())->assertCreated();
        $db = DB::connection('usuarios');
        $ruta = '/api/v1/farmacia/medicamentos/'.$db->table('items_inventario')->value('id');
        $anterior = 30;
        foreach (['45', '12.125', '0'] as $cantidad) {
            $datos = $this->getJson($ruta)->assertOk()->json('data');
            $datos['existencias'][0]['cantidad'] = $cantidad;
            $this->putJson($ruta, $datos)->assertOk();
            $this->assertDatabaseHas('existencias_lote', ['id' => $datos['existencias'][0]['id'], 'cantidad' => $cantidad], 'usuarios');
            $this->assertDatabaseHas('ajustes_existencias_farmacia', ['usuario_id' => self::USUARIO, 'cantidad_anterior' => $anterior, 'cantidad_nueva' => $cantidad], 'usuarios');
            $anterior = $cantidad;
        }
        $this->assertDatabaseCount('ajustes_existencias_farmacia', 3, 'usuarios');
        $this->assertDatabaseCount('ingresos_stock', 1, 'usuarios');
        $this->putJson($ruta, $datos)->assertConflict();
        $this->assertDatabaseCount('ajustes_existencias_farmacia', 3, 'usuarios');
    }

    #[TestWith(['-1'])]
    #[TestWith(['0.0001'])]
    #[TestWith(['100000000'])]
    #[TestWith(['abc'])]
    #[TestWith([null])]
    public function test_rechaza_cantidades_invalidas_sin_modificar_el_stock(mixed $cantidad): void
    {
        $this->prepararRegistro();
        $this->postJson('/api/v1/farmacia/medicamentos', $this->datosRegistro())->assertCreated();
        $ruta = '/api/v1/farmacia/medicamentos/'.DB::connection('usuarios')->table('items_inventario')->value('id');
        $datos = $this->getJson($ruta)->assertOk()->json('data');
        $datos['existencias'][0]['cantidad'] = $cantidad;
        $this->putJson($ruta, $datos)->assertUnprocessable()->assertJsonValidationErrors('existencias.0.cantidad');
        $this->assertDatabaseHas('existencias_lote', ['cantidad' => 30], 'usuarios');
        $this->assertDatabaseCount('ajustes_existencias_farmacia', 0, 'usuarios');
    }

    public function test_no_sobrescribe_una_venta_ocurrida_despues_de_abrir_el_formulario(): void
    {
        $this->prepararRegistro();
        $this->postJson('/api/v1/farmacia/medicamentos', $this->datosRegistro())->assertCreated();
        $db = DB::connection('usuarios');
        $ruta = '/api/v1/farmacia/medicamentos/'.$db->table('items_inventario')->value('id');
        $datos = $this->getJson($ruta)->assertOk()->json('data');
        $db->table('existencias_lote')->decrement('cantidad');
        $datos['existencias'][0]['cantidad'] = 40;
        $this->putJson($ruta, $datos)->assertConflict();
        $this->assertDatabaseHas('existencias_lote', ['cantidad' => 29], 'usuarios');
        $this->assertDatabaseCount('ajustes_existencias_farmacia', 0, 'usuarios');
    }

    public function test_rechaza_existencias_de_otro_item_y_revierte_todos_los_cambios(): void
    {
        $this->prepararRegistro();
        $registro = $this->datosRegistro();
        $this->postJson('/api/v1/farmacia/medicamentos', $registro)->assertCreated();
        $db = DB::connection('usuarios');
        $item = $db->table('items_inventario')->value('id');
        $registro['laboratorio'] = 'OTRO LABORATORIO';
        $registro['solicitud'] = (string) Str::uuid();
        $this->postJson('/api/v1/farmacia/medicamentos', $registro)->assertCreated();
        $datos = $this->getJson('/api/v1/farmacia/medicamentos/'.$item)->assertOk()->json('data');
        $datos['existencias'][0]['cantidad'] = 40;
        $datos['existencias'][] = ['id' => $db->table('existencias_lote')->max('id'), 'cantidad' => 100];
        $this->putJson('/api/v1/farmacia/medicamentos/'.$item, $datos)->assertForbidden();
        $this->assertSame(60.0, (float) $db->table('existencias_lote')->sum('cantidad'));
        $this->assertDatabaseCount('ajustes_existencias_farmacia', 0, 'usuarios');
    }

    public function test_ajusta_solo_el_lote_elegido_y_no_registra_cambios_sin_diferencia(): void
    {
        $this->prepararRegistro();
        $registro = $this->datosRegistro();
        $registro['lotes'][] = ['almacen' => 1, 'cantidad' => 12, 'lote' => 'SEGUNDO'];
        $this->postJson('/api/v1/farmacia/medicamentos', $registro)->assertCreated();
        $db = DB::connection('usuarios');
        $ruta = '/api/v1/farmacia/medicamentos/'.$db->table('items_inventario')->value('id');
        $datos = $this->getJson($ruta)->assertOk()->json('data');
        $this->putJson($ruta, $datos)->assertOk();
        $this->assertDatabaseCount('ajustes_existencias_farmacia', 0, 'usuarios');
        $datos = $this->getJson($ruta)->assertOk()->json('data');
        $datos['existencias'][1]['cantidad'] = 8;
        $this->putJson($ruta, $datos)->assertOk();
        $this->assertDatabaseHas('existencias_lote', ['id' => $datos['existencias'][0]['id'], 'cantidad' => 30], 'usuarios');
        $this->assertDatabaseHas('existencias_lote', ['id' => $datos['existencias'][1]['id'], 'cantidad' => 8], 'usuarios');
        $this->assertDatabaseCount('ajustes_existencias_farmacia', 1, 'usuarios');
    }

    public function test_permite_registrar_y_editar_el_mismo_nombre_con_distintos_laboratorios(): void
    {
        $this->prepararRegistro();
        $datos = $this->datosRegistro();
        $datos['barras'] = null;
        $this->postJson('/api/v1/farmacia/medicamentos', $datos)->assertCreated();
        $datos['solicitud'] = (string) Str::uuid();
        $datos['laboratorio'] = 'OTRA EMPRESA';
        $this->postJson('/api/v1/farmacia/medicamentos', $datos)->assertCreated();
        $this->assertDatabaseCount('items_inventario', 2, 'usuarios');
        $this->assertDatabaseCount('productos_base', 1, 'usuarios');
        $this->assertDatabaseCount('lotes_items', 2, 'usuarios');
        $this->assertDatabaseHas('items_inventario', ['nombre_comercial' => $datos['nombre'], 'marca' => 'BAGO'], 'usuarios');
        $id = DB::connection('usuarios')->table('items_inventario')->where('marca', 'OTRA EMPRESA')->value('id');
        $ruta = '/api/v1/farmacia/medicamentos/'.$id;
        $editar = $this->getJson($ruta)->assertOk()->json('data');
        $editar['laboratorio'] = 'TERCERA EMPRESA';
        $this->putJson($ruta, $editar)->assertOk()->assertJsonPath('data.nombre', $datos['nombre'])->assertJsonPath('data.laboratorio', 'TERCERA EMPRESA');
        $this->assertDatabaseCount('ingresos_stock', 2, 'usuarios');
        $this->assertDatabaseHas('existencias_lote', ['cantidad' => 30], 'usuarios');
    }

    public function test_repetir_nombre_no_permite_duplicar_el_mismo_item_ni_su_codigo_de_barras(): void
    {
        $this->prepararRegistro();
        $datos = $this->datosRegistro();
        $datos['barras'] = '7770000000001';
        $this->postJson('/api/v1/farmacia/medicamentos', $datos)->assertCreated();
        $datos['solicitud'] = (string) Str::uuid();
        $this->postJson('/api/v1/farmacia/medicamentos', $datos)->assertUnprocessable();
        $datos['laboratorio'] = 'OTRA EMPRESA';
        $this->postJson('/api/v1/farmacia/medicamentos', $datos)->assertUnprocessable();
        $this->assertDatabaseCount('items_inventario', 1, 'usuarios');
        $this->assertDatabaseCount('ingresos_stock', 1, 'usuarios');
    }
}
