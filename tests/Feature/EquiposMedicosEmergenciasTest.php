<?php

namespace Tests\Feature;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Flows\Farmacia\CatalogoCompartido;
use App\Http\Middleware\AutorizarEmergencias;
use App\Http\Middleware\RegistrarAuditoriaAccion;
use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class EquiposMedicosEmergenciasTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->prepararReferenciasContablesDePrueba();
    }

    public function test_preguardado_exige_sesion_y_permiso_de_enfermeria(): void
    {
        $this->postJson('/api/emergencias/qa/equipos/preguardar', [])->assertUnauthorized();
        $id = $this->prepararEquipos();
        $this->mock(AccesoCompartido::class)->shouldReceive('exigir')->andThrow(new HttpException(403));
        foreach (['preguardar', 'horario', 'quitar', 'finalizar'] as $accion) {
            $this->postJson("/api/emergencias/{$id}/equipos/{$accion}", [])->assertForbidden();
        }
        $this->assertDatabaseCount('cargos_atencion_emergencia', 0);
    }

    private function prepararEquipos(): string
    {
        $this->withoutMiddleware([AutorizarEmergencias::class, VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
        $this->actingAs(new GenericUser(['id' => '11111111-1111-4111-8111-111111111111', 'nombres' => 'Enfermeria', 'apellidos' => 'QA']));
        $this->mock(AccesoCompartido::class)->shouldReceive('exigir')->with('11111111-1111-4111-8111-111111111111', 'SIGNOS_VITALES_REGISTRAR')->andReturnNull();
        $this->mock(CatalogoCompartido::class)->shouldReceive('obtener')->andReturn([
            ['id' => 'servicio-1', 'codigo' => 'SRV-1', 'nombre' => 'Monitor QA', 'tipo' => 'servicio', 'tipoServicio' => 'EQUIPOS MEDICOS', 'modalidadCobro' => 'POR_HORA', 'unidad' => null, 'precio' => 40],
            ['id' => 'servicio-2', 'codigo' => 'SRV-2', 'nombre' => 'Equipo QA', 'tipo' => 'servicio', 'tipoServicio' => 'EQUIPOS MEDICOS', 'modalidadCobro' => 'USO_UNICO', 'unidad' => 'Unidad', 'precio' => 15],
            ['id' => 'servicio-3', 'codigo' => 'SRV-3', 'nombre' => 'Consulta QA', 'tipo' => 'servicio', 'tipoServicio' => 'CONSULTAS', 'unidad' => null, 'precio' => 20],
        ]);

        return $this->postJson('/api/emergencias', ['cubiculo' => '6'])->assertCreated()->json('id');
    }

    public function test_preguardado_persiste_sin_generar_cargos_y_exige_fin_antes_de_finalizar(): void
    {
        $this->freezeTime();
        $id = $this->prepararEquipos();
        $hora = '22222222-2222-4222-8222-222222222222';
        $unico = '33333333-3333-4333-8333-333333333333';
        $this->postJson("/api/emergencias/{$id}/equipos/preguardar", ['itemId' => 'servicio-1', 'registroId' => $hora, 'precio' => 1])->assertOk()->assertJsonPath('equiposPendientes.0.precio', 40);
        $this->postJson("/api/emergencias/{$id}/equipos/preguardar", ['itemId' => 'servicio-1', 'registroId' => $hora])->assertOk()->assertJsonCount(1, 'equiposPendientes');
        $this->postJson("/api/emergencias/{$id}/equipos/preguardar", ['itemId' => 'servicio-2', 'registroId' => $unico])->assertOk()->assertJsonPath('equiposPendientes.1.cantidad', 1);
        $this->getJson('/api/emergencias')->assertOk()->assertJsonCount(2, 'cuentas.0.equiposPendientes')->assertJsonCount(0, 'cuentas.0.consumos');
        $this->assertDatabaseCount('cargos_atencion_emergencia', 0);
        $this->postJson("/api/emergencias/{$id}/equipos/finalizar", ['registros' => [['id' => $hora, 'revision' => 1], ['id' => $unico, 'revision' => 1]]])->assertUnprocessable();
        $this->assertDatabaseCount('cargos_atencion_emergencia', 0);
        $this->postJson("/api/emergencias/{$id}/cierre", ['condicionEgreso' => 'vivo', 'causaEgreso' => 'hospitalaria'])->assertUnprocessable();
        $this->postJson("/api/emergencias/{$id}/equipos/preguardar", ['itemId' => 'servicio-3', 'registroId' => '44444444-4444-4444-8444-444444444444'])->assertUnprocessable();
    }

    public static function duracionesEquipos(): array
    {
        return [[1, 1], [3600, 1], [3601, 2], [5400, 2], [7200, 2], [7201, 3]];
    }

    #[DataProvider('duracionesEquipos')]
    public function test_finaliza_y_factura_horas_completas_sin_duplicar_cargos(int $segundos, int $horas): void
    {
        $this->freezeTime();
        $id = $this->prepararEquipos();
        $registro = '22222222-2222-4222-8222-222222222222';
        $unico = '33333333-3333-4333-8333-333333333333';
        $this->postJson("/api/emergencias/{$id}/equipos/preguardar", ['itemId' => 'servicio-1', 'registroId' => $registro])->assertOk();
        $this->postJson("/api/emergencias/{$id}/equipos/preguardar", ['itemId' => 'servicio-2', 'registroId' => $unico])->assertOk();
        $this->postJson("/api/emergencias/{$id}/equipos/horario", ['registroId' => $registro, 'revision' => 1, 'inicio' => now()->subSeconds($segundos)->toIso8601String(), 'fin' => now()->toIso8601String()])->assertOk();
        $datos = ['registros' => [['id' => $registro, 'revision' => 2], ['id' => $unico, 'revision' => 1]]];
        $this->postJson("/api/emergencias/{$id}/equipos/finalizar", $datos)->assertOk()->assertJsonCount(0, 'equiposPendientes')->assertJsonPath('consumos.0.cobroHorasEnteras', true);
        $this->postJson("/api/emergencias/{$id}/equipos/finalizar", $datos)->assertOk()->assertJsonCount(2, 'consumos');
        $this->assertDatabaseCount('cargos_atencion_emergencia', 2);
        config(['services.contable.token' => str_repeat('x', 48)]);
        $respuesta = $this->withToken(str_repeat('x', 48))->getJson('/api/integraciones/contable/cuentas-emergencias')->assertOk();
        $detalle = collect($respuesta->json('data.0.detalles'))->firstWhere('codigo', 'SRV-1');
        $this->assertEquals($horas, $detalle['cantidad']);
        $this->assertEquals($horas * 40, $detalle['importe']);
        $respuesta->assertJsonPath('data.0.total', $horas * 40 + 15);
    }

    public function test_horario_rechaza_fechas_invalidas_y_cambios_con_revision_antigua(): void
    {
        $this->freezeTime();
        $id = $this->prepararEquipos();
        $registro = '22222222-2222-4222-8222-222222222222';
        $this->postJson("/api/emergencias/{$id}/equipos/preguardar", ['itemId' => 'servicio-1', 'registroId' => $registro])->assertOk();
        $datos = ['registroId' => $registro, 'revision' => 1, 'inicio' => now()->subHour()->toIso8601String(), 'fin' => now()->toIso8601String()];
        $this->postJson("/api/emergencias/{$id}/equipos/horario", [...$datos, 'fin' => $datos['inicio']])->assertUnprocessable()->assertJsonValidationErrors('fin');
        $this->postJson("/api/emergencias/{$id}/equipos/horario", [...$datos, 'fin' => now()->addHour()->toIso8601String()])->assertUnprocessable()->assertJsonValidationErrors('fin');
        $this->postJson("/api/emergencias/{$id}/equipos/horario", $datos)->assertOk();
        $this->postJson("/api/emergencias/{$id}/equipos/horario", $datos)->assertConflict();
        $this->postJson("/api/emergencias/{$id}/equipos/finalizar", ['registros' => [['id' => $registro, 'revision' => 1]]])->assertConflict();
        $this->postJson("/api/emergencias/{$id}/equipos/quitar", ['registroId' => $registro, 'revision' => 1])->assertConflict();
        $this->postJson("/api/emergencias/{$id}/equipos/quitar", ['registroId' => $registro, 'revision' => 2])->assertOk()->assertJsonCount(0, 'equiposPendientes');
        $this->assertDatabaseCount('cargos_atencion_emergencia', 0);
    }

    public function test_modalidad_persistida_controla_consumos_y_conserva_tarifa_del_cargo(): void
    {
        $this->withoutMiddleware([AutorizarEmergencias::class, VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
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
        $this->withoutMiddleware([AutorizarEmergencias::class, VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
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
