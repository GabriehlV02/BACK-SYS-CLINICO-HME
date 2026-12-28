<?php

namespace Tests\Feature;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Http\Middleware\RegistrarAuditoriaAccion;
use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PublicacionesMuroTest extends TestCase
{
    private bool $administrador = true;

    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_12_28_145542_create_publicaciones_muro_table.php'))->up();
        $this->withoutMiddleware([VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
        $this->actingAs(new GenericUser(['id' => '11111111-1111-4111-8111-111111111111']));
        $this->mock(AccesoCompartido::class, function ($mock): void {
            $mock->shouldReceive('esAdministrador')->andReturnUsing(fn () => $this->administrador);
        });
    }

    private function datos(bool $publicado = true): array
    {
        return ['titulo' => 'Comunicado de prueba', 'descripcion' => "Primera línea\nSegunda línea", 'categoria' => 'comunicado', 'publicado' => $publicado];
    }

    public function test_publica_texto_y_solo_muestra_publicaciones_visibles_sin_datos_internos(): void
    {
        $this->postJson('/api/v1/muro', $this->datos())->assertCreated();
        $this->postJson('/api/v1/muro', $this->datos(false))->assertCreated();
        $this->getJson('/api/public/muro')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.tipo', 'texto')->assertJsonPath('data.0.descripcion', "Primera línea\nSegunda línea")
            ->assertJsonMissingPath('data.0.creado_por')->assertJsonMissingPath('data.0.archivo_ruta');
        $this->getJson('/api/v1/muro')->assertOk()->assertJsonPath('total', 2);
        $this->assertDatabaseCount('publicaciones_muro', 2);
    }

    public function test_imagen_publica_se_entrega_y_al_ocultarla_deja_de_ser_accesible(): void
    {
        Storage::fake('local');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
        $archivo = UploadedFile::fake()->createWithContent('comunicado.png', $png);
        $respuesta = $this->post('/api/v1/muro', [...$this->datos(), 'archivo' => $archivo], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.tipo', 'imagen');
        $id = $respuesta->json('data.id');
        $ruta = DB::table('publicaciones_muro')->where('id', $id)->value('archivo_ruta');
        Storage::disk('local')->assertExists($ruta);
        $this->get('/api/public/muro/'.$id.'/archivo')->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->postJson('/api/v1/muro/'.$id, $this->datos(false))->assertOk()->assertJsonPath('data.publicado', false);
        $this->get('/api/public/muro/'.$id.'/archivo')->assertNotFound();
        Storage::disk('local')->assertExists($ruta);
        $this->postJson('/api/v1/muro/'.$id, [...$this->datos(), 'quitar_archivo' => true])->assertOk()->assertJsonPath('data.tipo', 'texto');
        Storage::disk('local')->assertMissing($ruta);
    }

    public function test_solo_administradores_pueden_crear_editar_eliminar_y_ver_borradores(): void
    {
        $id = $this->postJson('/api/v1/muro', $this->datos())->assertCreated()->json('data.id');
        $this->administrador = false;
        $this->getJson('/api/v1/muro')->assertForbidden();
        $this->postJson('/api/v1/muro', $this->datos())->assertForbidden();
        $this->postJson('/api/v1/muro/'.$id, $this->datos(false))->assertForbidden();
        $this->deleteJson('/api/v1/muro/'.$id)->assertForbidden();
        $this->getJson('/api/public/muro')->assertOk()->assertJsonPath('total', 1);
        $this->assertDatabaseCount('publicaciones_muro', 1);
    }

    public function test_rechaza_archivos_activos_y_valida_campos_de_la_publicacion(): void
    {
        Storage::fake('local');
        $archivo = UploadedFile::fake()->createWithContent('contenido.html', '<script>alert(1)</script>');
        $this->post('/api/v1/muro', [...$this->datos(), 'archivo' => $archivo], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('archivo');
        $this->postJson('/api/v1/muro', [...$this->datos(), 'titulo' => '', 'categoria' => 'otro'])->assertUnprocessable()->assertJsonValidationErrors(['titulo', 'categoria']);
        $this->assertDatabaseCount('publicaciones_muro', 0);
    }

    public function test_edita_el_contenido_y_elimina_su_publicacion(): void
    {
        $id = $this->postJson('/api/v1/muro', $this->datos())->assertCreated()->json('data.id');
        $this->postJson('/api/v1/muro/'.$id, [...$this->datos(), 'titulo' => 'Título actualizado'])->assertOk()->assertJsonPath('data.titulo', 'Título actualizado');
        $this->assertDatabaseHas('publicaciones_muro', ['id' => $id, 'titulo' => 'Título actualizado']);
        $this->deleteJson('/api/v1/muro/'.$id)->assertOk();
        $this->assertDatabaseCount('publicaciones_muro', 0);
        $this->getJson('/api/public/muro')->assertJsonPath('total', 0);
    }
}
