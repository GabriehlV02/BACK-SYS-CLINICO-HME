<?php

namespace Tests\Feature;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Http\Middleware\RegistrarAuditoriaAccion;
use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Auth\GenericUser;
use Tests\TestCase;

class ReferenciasLaboratorioTest extends TestCase
{
    public function test_guarda_referencia_valida_rechaza_rangos_invalidos_y_cambios_con_revision_antigua(): void
    {
        (require database_path('migrations/2026_12_17_235000_create_laboratorio_referencias.php'))->up();
        (require database_path('migrations/2026_12_17_235100_add_empresa_descripcion_to_laboratorio_referencias.php'))->up();
        $this->withoutMiddleware([VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
        $this->actingAs(new GenericUser(['id' => 'qa-admin']));
        $this->mock(AccesoCompartido::class)->shouldReceive('esAdministrador')->andReturn(true);
        $datos = ['nombre' => 'Parámetro QA', 'unidad' => 'unidad QA', 'numerico' => true,
            'empresa' => 'Empresa QA', 'descripcion' => 'Descripción del reactivo QA',
            'referencia' => '1 - 2', 'rango' => ['minimo' => 1, 'maximo' => 2], 'activo' => true, 'revision' => 0];
        $ruta = '/api/v1/laboratorio/referencias';
        $id = $this->postJson($ruta, $datos)->assertCreated()->json('id');
        $this->getJson($ruta)->assertOk()->assertJsonPath('data.0.nombre', 'Parámetro QA')
            ->assertJsonPath('data.0.empresa', 'Empresa QA')->assertJsonPath('data.0.descripcion', 'Descripción del reactivo QA')
            ->assertJsonPath('data.0.rango.minimo', 1)->assertJsonPath('data.0.revision', 1);
        $this->putJson("$ruta/$id", $datos)->assertStatus(409);
        $datos['revision'] = 1;
        $datos['rango'] = ['minimo' => 5, 'maximo' => 2];
        $this->putJson("$ruta/$id", $datos)->assertUnprocessable();
        $datos['rango'] = ['minimo' => 1, 'maximo' => 2];
        $datos['activo'] = false;
        $this->putJson("$ruta/$id", $datos)->assertOk();
        $this->getJson($ruta)->assertJsonPath('data.0.activo', false)->assertJsonPath('data.0.revision', 2);
        $this->assertDatabaseCount('laboratorio_referencias', 1);
    }
}
