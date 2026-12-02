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
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ActivosEmergenciasTest extends TestCase
{
    use RefreshDatabase;

    private function autorizar(bool $permitir = true): void
    {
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
    }

    public function test_requiere_permiso_para_registrar_y_consultar(): void
    {
        $this->autorizar(false);
        $this->getJson('/api/v1/emergencias/activos')->assertForbidden();
        $this->postJson('/api/v1/emergencias/activos', $this->datos())->assertForbidden();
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
