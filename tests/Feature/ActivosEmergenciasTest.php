<?php

namespace Tests\Feature;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Http\Middleware\RegistrarAuditoriaAccion;
use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ActivosEmergenciasTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->prepararReferenciasContablesDePrueba();
    }

    public function test_separa_listados_filtros_y_registros_por_area(): void
    {
        $this->autorizar();
        $rutas = ['/api/v1/emergencias/activos', '/api/v1/inventario/triaje-ambulatorio/activos', '/api/v1/inventario/internacion/activos', '/api/v1/inventario/uci/activos', '/api/v1/inventario/quirofano/activos'];
        foreach ($rutas as $indice => $ruta) {
            $this->postJson($ruta, [...$this->datos(), 'codigo' => 'AREA-'.$indice, 'marca' => 'Marca '.$indice, 'area' => 'otra'])->assertCreated();
        }
        foreach ($rutas as $indice => $ruta) {
            $this->getJson($ruta)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.almacen_id', 7)
                ->assertJsonPath('data.0.codigo', 'AREA-'.$indice)
                ->assertJsonPath('marcas', ['Marca '.$indice])->assertJsonCount(1, 'tipos');
        }
        $this->assertDatabaseHas('activos_emergencias', ['codigo' => 'AREA-0', 'area' => 'emergencias']);
        $this->assertDatabaseHas('activos_emergencias', ['codigo' => 'AREA-1', 'area' => 'triaje-ambulatorio']);
        $this->assertDatabaseHas('activos_emergencias', ['codigo' => 'AREA-2', 'area' => 'internacion']);
        $this->assertDatabaseHas('activos_emergencias', ['codigo' => 'AREA-3', 'area' => 'uci']);
        $this->assertDatabaseHas('activos_emergencias', ['codigo' => 'AREA-4', 'area' => 'quirofano']);
        $this->getJson('/api/v1/inventario/otra/activos')->assertNotFound();
    }

    public function test_asigna_almacen_al_servicio_y_lo_persiste_en_el_activo(): void
    {
        $this->autorizar();
        DB::table('servicios_atencion_signos')->where('id', 'emergencias')->update(['almacen_id' => null]);
        $db = DB::connection('usuarios');
        $db->statement('CREATE TABLE sucursales_inventario (id bigint primary key, nombre text, activo boolean)');
        $db->statement('CREATE TABLE almacenes_inventario (id bigint primary key, sucursal_id bigint, nombre text, activo boolean)');
        $db->table('sucursales_inventario')->insert(['id' => 1, 'nombre' => 'HOSPITAL', 'activo' => true]);
        $db->table('almacenes_inventario')->insert(['id' => 9, 'sucursal_id' => 1, 'nombre' => 'EMERGENCIAS', 'activo' => true]);
        $this->mock(AccesoCompartido::class, function ($mock) use ($db): void {
            $mock->shouldReceive('esAdministrador')->andReturnTrue();
            $mock->shouldReceive('almacenesPermitidos')->andReturnNull();
            $mock->shouldReceive('conexion')->andReturn($db);
        });
        $this->postJson('/api/v1/emergencias/activos', $this->datos())->assertUnprocessable();
        $url = '/api/v1/enfermeria/almacenes-servicios';
        $this->putJson($url.'/emergencias', ['almacen_id' => 99])->assertForbidden();
        $this->putJson($url.'/emergencias', ['almacen_id' => 9])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonFragment(['id' => 'emergencias', 'almacen_id' => 9]);
        $this->getJson('/api/v1/enfermeria/insumos/stock?area=emergencias&almacen_id=7')->assertConflict();
        $this->postJson('/api/v1/emergencias/activos', [...$this->datos(), 'almacen_id' => 7])->assertCreated();
        $this->assertDatabaseHas('activos_emergencias', ['area' => 'emergencias', 'almacen_id' => 9]);
    }

    public function test_las_fotos_no_se_consultan_desde_otra_area(): void
    {
        Storage::fake('local');
        $this->autorizar();
        Storage::disk('local')->put('activos-emergencias/prueba.png', 'foto');
        $id = DB::table('activos_emergencias')->insertGetId([
            ...$this->datos(), 'area' => 'internacion', 'foto_path' => 'activos-emergencias/prueba.png',
            'registrado_por' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->get('/api/v1/inventario/internacion/activos/'.$id.'/foto')->assertOk();
        $this->get('/api/v1/inventario/triaje-ambulatorio/activos/'.$id.'/foto')->assertNotFound();
        $this->get('/api/v1/inventario/uci/activos/'.$id.'/foto')->assertNotFound();
        $this->get('/api/v1/inventario/quirofano/activos/'.$id.'/foto')->assertNotFound();
        $this->get('/api/v1/emergencias/activos/'.$id.'/foto')->assertNotFound();
    }

    public function test_las_nuevas_areas_exigen_permiso_de_inventario(): void
    {
        $this->autorizar(false);
        foreach (['triaje-ambulatorio', 'internacion', 'uci', 'quirofano'] as $area) {
            $this->getJson('/api/v1/inventario/'.$area.'/activos')->assertForbidden();
            $this->postJson('/api/v1/inventario/'.$area.'/activos', $this->datos())->assertForbidden();
        }
    }

    private function autorizar(bool $permitir = true): void
    {
        DB::table('servicios_atencion_signos')->update(['almacen_id' => 7]);
        $this->withoutMiddleware([VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
        $this->actingAs(new GenericUser(['id' => (string) Str::uuid()]));
        $this->mock(AccesoCompartido::class, function ($mock) use ($permitir): void {
            $mock->shouldReceive('esAdministrador')->andReturn($permitir);
            if (! $permitir) {
                $mock->shouldReceive('exigir')->withArgs(fn ($id, $permiso) => $permiso === 'INVENTARIO_GESTIONAR')->andThrow(new HttpException(403));
            }
        });
    }

    private function datos(): array
    {
        return ['nombre' => 'Monitor de prueba', 'tipo' => 'Equipo médico', 'codigo' => 'tri-qa-1', 'cantidad' => 2, 'piezas' => 3, 'marca' => 'Marca QA', 'medidas' => '30 x 20 cm', 'observaciones' => 'Equipo QA'];
    }

    public function test_rechaza_solicitudes_sin_sesion(): void
    {
        $this->getJson('/api/v1/emergencias/activos')->assertUnauthorized();
        $this->postJson('/api/v1/emergencias/activos', $this->datos())->assertUnauthorized();
        $this->getJson('/api/v1/emergencias/activos/1')->assertUnauthorized();
        $this->putJson('/api/v1/emergencias/activos/1', $this->datos())->assertUnauthorized();
        $this->deleteJson('/api/v1/emergencias/activos/1')->assertUnauthorized();
    }

    public function test_requiere_permiso_para_registrar_y_consultar(): void
    {
        $this->autorizar(false);
        $this->getJson('/api/v1/emergencias/activos')->assertForbidden();
        $this->postJson('/api/v1/emergencias/activos', $this->datos())->assertForbidden();
        foreach (['emergencias', 'triaje-ambulatorio', 'internacion', 'uci', 'quirofano', 'ambulancia'] as $area) {
            $ruta = $area === 'emergencias' ? '/api/v1/emergencias/activos/1' : '/api/v1/inventario/'.$area.'/activos/1';
            $this->getJson($ruta)->assertForbidden();
            $this->putJson($ruta, $this->datos())->assertForbidden();
            $this->deleteJson($ruta)->assertForbidden();
        }
    }

    public function test_registra_lista_y_filtra_sin_exponer_rutas_de_foto(): void
    {
        $this->autorizar();
        $this->postJson('/api/v1/emergencias/activos', $this->datos())->assertCreated();
        $this->postJson('/api/v1/emergencias/activos', [...$this->datos(), 'nombre' => 'Camilla', 'codigo' => 'TRI-QA-2', 'cantidad' => 0, 'marca' => 'Otra'])->assertCreated();
        $this->assertDatabaseHas('activos_emergencias', ['codigo' => 'TRI-QA-1', 'cantidad' => 2, 'piezas' => 3]);
        $this->getJson('/api/v1/emergencias/activos?buscar=monitor&marca=Marca%20QA&existencias=con&foto=sin')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.codigo', 'TRI-QA-1')->assertJsonMissingPath('data.0.foto_path');
        $this->getJson('/api/v1/emergencias/activos?existencias=sin')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.nombre', 'Camilla');
        $this->getJson('/api/v1/emergencias/activos?buscar=inexistente')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/v1/emergencias/activos?buscar=%27%20OR%201%3D1')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_rechaza_codigos_duplicados_cantidades_invalidas_y_archivos_ajenos(): void
    {
        $this->autorizar();
        $this->postJson('/api/v1/emergencias/activos', $this->datos())->assertCreated();
        $this->postJson('/api/v1/emergencias/activos', [...$this->datos(), 'codigo' => ' TRI-QA-1 '])->assertUnprocessable()->assertJsonValidationErrors('codigo');
        $this->postJson('/api/v1/emergencias/activos', [...$this->datos(), 'codigo' => 'nuevo', 'cantidad' => -1, 'piezas' => 0])->assertUnprocessable()->assertJsonValidationErrors(['cantidad', 'piezas']);
        $this->postJson('/api/v1/emergencias/activos', [...$this->datos(), 'codigo' => 'nuevo', 'foto' => UploadedFile::fake()->create('archivo.pdf', 10, 'application/pdf')])->assertUnprocessable()->assertJsonValidationErrors('foto');
        $this->assertDatabaseCount('activos_emergencias', 1);
    }

    public function test_filtra_por_tipo_y_marca_juntos_y_exige_tipo_al_registrar(): void
    {
        $this->autorizar();
        $this->postJson('/api/v1/emergencias/activos', $this->datos())->assertCreated();
        $this->postJson('/api/v1/emergencias/activos', [...$this->datos(), 'codigo' => 'TRI-QA-2', 'tipo' => 'Mobiliario'])->assertCreated();
        $this->postJson('/api/v1/emergencias/activos', [...$this->datos(), 'codigo' => 'TRI-QA-3', 'tipo' => 'Mobiliario', 'marca' => 'Otra'])->assertCreated();
        $this->getJson('/api/v1/emergencias/activos?tipo=Mobiliario&marca=Marca%20QA')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.codigo', 'TRI-QA-2')->assertJsonPath('data.0.tipo', 'Mobiliario')->assertJsonCount(2, 'tipos');
        $this->postJson('/api/v1/emergencias/activos', [...$this->datos(), 'codigo' => 'TRI-QA-4', 'tipo' => ''])->assertUnprocessable()->assertJsonValidationErrors('tipo');
    }

    public function test_guarda_foto_privada_y_exige_permiso_para_descargarla(): void
    {
        Storage::fake('local');
        $this->autorizar();
        $imagen = UploadedFile::fake()->createWithContent('foto.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aD1sAAAAASUVORK5CYII='));
        $id = $this->postJson('/api/v1/emergencias/activos', [...$this->datos(), 'foto' => $imagen])->assertCreated()->json('data.id');
        Storage::disk('local')->assertExists('activos-emergencias/'.$imagen->hashName());
        $this->getJson('/api/v1/emergencias/activos?foto=con')->assertJsonPath('total', 1)->assertJsonPath('data.0.tiene_foto', 1);
        $this->get('/api/v1/emergencias/activos/'.$id.'/foto')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get('/api/v1/emergencias/activos/99999/foto')->assertNotFound();
    }

    #[TestWith(['emergencias'])]
    #[TestWith(['triaje-ambulatorio'])]
    #[TestWith(['internacion'])]
    #[TestWith(['uci'])]
    #[TestWith(['quirofano'])]
    #[TestWith(['ambulancia'])]
    public function test_edita_y_elimina_activos_en_cada_servicio(string $area): void
    {
        $this->autorizar();
        $ruta = $area === 'emergencias' ? '/api/v1/emergencias/activos' : '/api/v1/inventario/'.$area.'/activos';
        $id = $this->postJson($ruta, $this->datos())->assertCreated()->json('data.id');
        $datos = $this->getJson($ruta.'/'.$id)->assertOk()->assertJsonMissingPath('data.foto_path')->json('data');
        $autor = DB::table('activos_emergencias')->where('id', $id)->value('registrado_por');
        $this->putJson($ruta.'/'.$id, [...$datos, 'nombre' => 'Monitor actualizado', 'cantidad' => 5, 'piezas' => 4, 'area' => 'otra', 'almacen_id' => 999, 'registrado_por' => 'otro'])
            ->assertOk()->assertJsonPath('data.nombre', 'Monitor actualizado')->assertJsonPath('data.cantidad', 5);
        $this->assertDatabaseHas('activos_emergencias', ['id' => $id, 'area' => $area, 'almacen_id' => 7, 'registrado_por' => $autor, 'cantidad' => 5, 'piezas' => 4]);
        $version = $this->getJson($ruta.'/'.$id)->assertOk()->json('data.version');
        $this->deleteJson($ruta.'/'.$id, ['version' => $version])->assertOk();
        $this->assertDatabaseMissing('activos_emergencias', ['id' => $id]);
        $this->getJson($ruta.'/'.$id)->assertNotFound();
        $this->getJson($ruta)->assertOk()->assertJsonPath('total', 0);
    }

    public function test_no_permite_editar_ni_eliminar_un_activo_desde_otra_area(): void
    {
        $this->autorizar();
        $ruta = '/api/v1/inventario/internacion/activos';
        $id = $this->postJson($ruta, $this->datos())->assertCreated()->json('data.id');
        $datos = $this->getJson($ruta.'/'.$id)->assertOk()->json('data');
        foreach (['/api/v1/emergencias/activos', '/api/v1/inventario/uci/activos', '/api/v1/inventario/ambulancia/activos'] as $otra) {
            $this->getJson($otra.'/'.$id)->assertNotFound();
            $this->putJson($otra.'/'.$id, [...$datos, 'nombre' => 'No autorizado'])->assertNotFound();
            $this->deleteJson($otra.'/'.$id, ['version' => $datos['version']])->assertNotFound();
        }
        $this->assertDatabaseHas('activos_emergencias', ['id' => $id, 'area' => 'internacion', 'nombre' => 'Monitor de prueba']);
    }

    public function test_rechaza_la_edicion_y_el_borrado_si_el_activo_cambio_en_otra_sesion(): void
    {
        $this->autorizar();
        $ruta = '/api/v1/emergencias/activos';
        $id = $this->postJson($ruta, $this->datos())->assertCreated()->json('data.id');
        $datos = $this->getJson($ruta.'/'.$id)->assertOk()->json('data');
        $this->putJson($ruta.'/'.$id, [...$datos, 'cantidad' => 10])->assertOk();
        $this->putJson($ruta.'/'.$id, [...$datos, 'cantidad' => 20])->assertConflict();
        $this->deleteJson($ruta.'/'.$id, ['version' => $datos['version']])->assertConflict();
        $this->assertDatabaseHas('activos_emergencias', ['id' => $id, 'cantidad' => 10]);
    }

    public function test_exige_version_para_editar_y_eliminar(): void
    {
        $this->autorizar();
        $ruta = '/api/v1/emergencias/activos';
        $id = $this->postJson($ruta, $this->datos())->assertCreated()->json('data.id');
        $this->putJson($ruta.'/'.$id, $this->datos())->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->deleteJson($ruta.'/'.$id)->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertDatabaseHas('activos_emergencias', ['id' => $id, 'cantidad' => 2]);
    }

    public function test_valida_la_edicion_y_conserva_la_foto_si_no_se_cambia(): void
    {
        Storage::fake('local');
        $this->autorizar();
        $ruta = '/api/v1/emergencias/activos';
        $imagen = UploadedFile::fake()->createWithContent('original.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aD1sAAAAASUVORK5CYII='));
        $id = $this->postJson($ruta, [...$this->datos(), 'foto' => $imagen])->assertCreated()->json('data.id');
        $datos = $this->getJson($ruta.'/'.$id)->assertOk()->json('data');
        $this->putJson($ruta.'/'.$id, [...$datos, 'cantidad' => -1, 'piezas' => 0])->assertUnprocessable()->assertJsonValidationErrors(['cantidad', 'piezas']);
        $this->putJson($ruta.'/'.$id, [...$datos, 'foto' => UploadedFile::fake()->create('documento.pdf', 1)])->assertUnprocessable()->assertJsonValidationErrors('foto');
        $this->postJson($ruta, [...$this->datos(), 'codigo' => 'OTRO'])->assertCreated();
        $this->putJson($ruta.'/'.$id, [...$datos, 'codigo' => 'otro'])->assertUnprocessable()->assertJsonValidationErrors('codigo');
        $this->putJson($ruta.'/'.$id, [...$datos, 'nombre' => 'Conserva foto'])->assertOk()->assertJsonPath('data.tiene_foto', 1);
        Storage::disk('local')->assertExists('activos-emergencias/'.$imagen->hashName());
        $this->assertDatabaseHas('activos_emergencias', ['id' => $id, 'codigo' => 'TRI-QA-1', 'cantidad' => 2]);
    }

    public function test_reemplaza_foto_por_formulario_y_la_elimina_al_borrar_el_activo(): void
    {
        Storage::fake('local');
        $this->autorizar();
        $ruta = '/api/v1/emergencias/activos';
        $contenido = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aD1sAAAAASUVORK5CYII=');
        $original = UploadedFile::fake()->createWithContent('original.png', $contenido);
        $id = $this->postJson($ruta, [...$this->datos(), 'foto' => $original])->assertCreated()->json('data.id');
        $datos = $this->getJson($ruta.'/'.$id)->assertOk()->json('data');
        $nueva = UploadedFile::fake()->createWithContent('nueva.png', $contenido);
        $this->post($ruta.'/'.$id, [...$datos, '_method' => 'PUT', 'foto' => $nueva], ['Accept' => 'application/json'])->assertOk();
        Storage::disk('local')->assertMissing('activos-emergencias/'.$original->hashName());
        Storage::disk('local')->assertExists('activos-emergencias/'.$nueva->hashName());
        $datos = $this->getJson($ruta.'/'.$id)->assertOk()->json('data');
        $this->deleteJson($ruta.'/'.$id, ['version' => $datos['version']])->assertOk();
        Storage::disk('local')->assertMissing('activos-emergencias/'.$nueva->hashName());
    }

    public function test_permite_quitar_la_foto_sin_eliminar_el_activo(): void
    {
        Storage::fake('local');
        $this->autorizar();
        $ruta = '/api/v1/emergencias/activos';
        $imagen = UploadedFile::fake()->createWithContent('original.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aD1sAAAAASUVORK5CYII='));
        $id = $this->postJson($ruta, [...$this->datos(), 'foto' => $imagen])->assertCreated()->json('data.id');
        $datos = $this->getJson($ruta.'/'.$id)->assertOk()->json('data');
        $otra = UploadedFile::fake()->createWithContent('otra.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aD1sAAAAASUVORK5CYII='));
        $this->post($ruta.'/'.$id, [...$datos, '_method' => 'PUT', 'quitar_foto' => 1, 'foto' => $otra], ['Accept' => 'application/json'])->assertUnprocessable();
        Storage::disk('local')->assertExists('activos-emergencias/'.$imagen->hashName());
        $this->putJson($ruta.'/'.$id, [...$datos, 'quitar_foto' => true])->assertOk()->assertJsonPath('data.tiene_foto', 0);
        $this->assertDatabaseHas('activos_emergencias', ['id' => $id, 'foto_path' => null]);
        Storage::disk('local')->assertMissing('activos-emergencias/'.$imagen->hashName());
    }

    public function test_no_permite_descargar_fotos_sin_permiso_de_inventario(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('activos-emergencias/foto.png', 'foto');
        $id = DB::table('activos_emergencias')->insertGetId([
            ...$this->datos(), 'foto_path' => 'activos-emergencias/foto.png', 'registrado_por' => (string) Str::uuid(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->autorizar(false);
        $this->get('/api/v1/emergencias/activos/'.$id.'/foto')->assertForbidden();
    }
}
