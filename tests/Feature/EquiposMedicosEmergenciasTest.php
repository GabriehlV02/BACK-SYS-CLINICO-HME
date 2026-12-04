<?php

namespace Tests\Feature;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Flows\Farmacia\CatalogoCompartido;
use App\Http\Middleware\RegistrarAuditoriaAccion;
use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EquiposMedicosEmergenciasTest extends TestCase
{
    use RefreshDatabase;

    public function test_modalidad_persistida_controla_consumos_y_conserva_tarifa_del_cargo(): void
    {
        $this->withoutMiddleware([VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
        $this->freezeTime();
        $this->mock(CatalogoCompartido::class)->shouldReceive('obtener')->andReturn([
            ['id' => 'servicio-1', 'codigo' => 'SRV-1', 'nombre' => 'Monitor QA', 'tipo' => 'servicio', 'tipoServicio' => 'EQUIPOS MEDICOS', 'modalidadCobro' => 'POR_HORA', 'unidad' => null, 'precio' => 40],
            ['id' => 'servicio-2', 'codigo' => 'SRV-2', 'nombre' => 'Equipo QA', 'tipo' => 'servicio', 'tipoServicio' => 'EQUIPOS MEDICOS', 'modalidadCobro' => 'USO_UNICO', 'unidad' => 'HORA', 'precio' => 15],
        ]);
        $cuenta = $this->postJson('/api/emergencias', ['cubiculo' => '6'])->assertCreated();
        $id = $cuenta->json('id');
        $datos = ['itemId' => 'servicio-1', 'cantidad' => 1, 'porHora' => false, 'registroId' => '22222222-2222-4222-8222-222222222222'];
        $this->postJson("/api/emergencias/{$id}/consumos", $datos)->assertUnprocessable();
        $this->assertDatabaseCount('cargos_atencion_emergencia', 0);
        $this->postJson("/api/emergencias/{$id}/consumos", [...$datos, 'porHora' => true, 'precio' => 1])->assertOk()
            ->assertJsonPath('consumos.0.modalidadCobro', 'POR_HORA')->assertJsonPath('consumos.0.precio', 40)->assertJsonPath('consumos.0.porHora', true);
        $cargo = json_decode(DB::table('cargos_atencion_emergencia')->where('registro_id', $datos['registroId'])->value('datos'), true);
        $this->assertSame('POR_HORA', $cargo['modalidadCobro']);
        $this->assertSame(40, $cargo['precio']);
        $this->travel(1)->hours();
        $this->postJson("/api/emergencias/{$id}/finalizar-consumo", ['registroId' => $datos['registroId']])->assertOk();
        $unico = ['itemId' => 'servicio-2', 'cantidad' => 2, 'porHora' => true, 'registroId' => '33333333-3333-4333-8333-333333333333'];
        $this->postJson("/api/emergencias/{$id}/consumos", $unico)->assertUnprocessable();
        $this->postJson("/api/emergencias/{$id}/consumos", [...$unico, 'porHora' => false])->assertOk()->assertJsonPath('consumos.1.modalidadCobro', 'USO_UNICO');
        $this->assertDatabaseCount('cargos_atencion_emergencia', 2);
    }

    public function test_aplica_orden_por_hora_sin_depender_de_la_unidad_de_medida(): void
    {
        $this->withoutMiddleware([VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
        Schema::create('roles_equipos_prueba', function (Blueprint $table): void {
            $table->string('codigo');
            $table->string('nombre');
        });
        $this->mock(AccesoCompartido::class)->shouldReceive('roles')->andReturn(DB::table('roles_equipos_prueba as r'));
        $this->actingAs(new GenericUser(['id' => '11111111-1111-4111-8111-111111111111', 'nombres' => 'Medico', 'apellidos' => 'QA']));
        $this->mock(CatalogoCompartido::class)->shouldReceive('obtener')->andReturn([
            ['id' => 'servicio-1', 'codigo' => 'SRV-1', 'nombre' => 'Monitor QA', 'tipo' => 'servicio', 'modalidadCobro' => 'POR_HORA', 'unidad' => null, 'precio' => 40],
        ]);
        $id = $this->postJson('/api/emergencias', ['cubiculo' => '6'])->assertCreated()->json('id');
        $orden = $this->postJson("/api/emergencias/{$id}/orden", ['tipo' => 'servicio', 'titulo' => 'Monitor QA', 'itemId' => 'servicio-1', 'porHora' => true])->assertOk()->json('ordenes.0');
        $this->postJson("/api/emergencias/{$id}/aplicar-orden", ['ordenId' => $orden['id'], 'revision' => $orden['revision'], 'itemId' => 'servicio-1', 'cantidad' => 1, 'registroId' => '22222222-2222-4222-8222-222222222222'])
            ->assertOk()->assertJsonPath('consumos.0.porHora', true);
        $this->assertDatabaseCount('cargos_atencion_emergencia', 1);
    }
}
