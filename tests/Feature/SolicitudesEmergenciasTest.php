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
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SolicitudesEmergenciasTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->prepararReferenciasContablesDePrueba();
    }

    private function cuenta(): string
    {
        $this->withoutMiddleware([AutorizarEmergencias::class, VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
        $this->actingAs(new GenericUser(['id' => '11111111-1111-4111-8111-111111111111', 'nombres' => 'Medico', 'apellidos' => 'QA']));
        Schema::create('roles_solicitud_qa', function (Blueprint $table): void {
            $table->string('codigo');
            $table->string('nombre');
        });
        DB::table('roles_solicitud_qa')->insert(['codigo' => 'MEDICO', 'nombre' => 'Medico']);
        $this->partialMock(AccesoCompartido::class, function ($mock): void {
            $mock->shouldReceive('roles')->andReturn(DB::table('roles_solicitud_qa as r'));
            $mock->shouldReceive('exigir')->andReturnNull();
        });
        $this->mock(CatalogoCompartido::class)->shouldNotReceive('obtener');

        return $this->postJson('/api/emergencias', ['cubiculo' => '6'])->assertCreated()->json('id');
    }

    public function test_medicamento_es_orden_sin_cargo_y_requiere_datos_de_inventario_para_administrar(): void
    {
        $id = $this->cuenta();
        $orden = ['id' => '22222222-2222-4222-8222-222222222222', 'tipo' => 'medicamento', 'titulo' => 'Medicamento QA', 'itemId' => 'item-1', 'dosis' => 'Dosis QA', 'via' => 'Via QA', 'frecuencia' => 'Frecuencia QA', 'duracion' => 'Duracion QA'];
        $this->postJson("/api/emergencias/$id/orden", $orden)->assertOk()->assertJsonPath('ordenes.0.estado', 'pendiente')->assertJsonCount(0, 'consumos');
        $this->postJson("/api/emergencias/$id/orden", $orden)->assertOk()->assertJsonCount(1, 'ordenes');
        $this->assertDatabaseCount('solicitudes_estudios_emergencia', 0);
        $aplicacion = ['ordenId' => $orden['id'], 'revision' => 1, 'registroId' => '33333333-3333-4333-8333-333333333333', 'cantidad' => 1, 'observacion' => 'Administracion QA'];
        $url = "/api/emergencias/$id/aplicar-orden";
        $this->postJson($url, $aplicacion)->assertUnprocessable();
        $this->assertDatabaseCount('cargos_atencion_emergencia', 0);
        $this->postJson("/api/emergencias/$id/cancelar-orden", ['ordenId' => $orden['id'], 'revision' => 1, 'motivo' => 'Suspension QA'])->assertOk()->assertJsonPath('ordenes.0.estado', 'cancelada');
        $this->postJson($url, [...$aplicacion, 'revision' => 2, 'registroId' => '55555555-5555-4555-8555-555555555555'])->assertUnprocessable();
    }

    public function test_imagenologia_crea_estudio_y_cargo_directos_sin_duplicar_y_laboratorio_sigue_sin_cargo(): void
    {
        $id = $this->cuenta();
        $this->mock(CatalogoCompartido::class)->shouldReceive('obtener')->once()->andReturn([
            ['id' => 'servicio-1', 'tipo' => 'servicio', 'nombre' => 'RADIOGRAFIA QA', 'precio' => 150, 'codigo' => 'SRV-000001'],
        ]);
        $laboratorio = ['id' => '22222222-2222-4222-8222-222222222222', 'tipo' => 'laboratorio', 'titulo' => 'Laboratorio QA', 'estudios' => [['id' => 'lab-qa', 'nombre' => 'Estudio QA']]];
        $imagen = ['id' => '33333333-3333-4333-8333-333333333333', 'tipo' => 'imagenologia', 'titulo' => 'Imagen QA', 'estudios' => [['id' => 'imagen-qa', 'itemId' => 'servicio-1', 'tipo' => 'Radiografia QA', 'contraste' => 'sin contraste', 'regiones' => ['Region QA']]]];
        $url = "/api/emergencias/$id/orden";
        $this->postJson($url, $laboratorio)->assertOk()->assertJsonPath('ordenes.0.estadoSolicitud', 'pendiente');
        $this->postJson($url, $laboratorio)->assertOk()->assertJsonCount(1, 'ordenes');
        $this->postJson($url, [...$laboratorio, 'titulo' => 'Cambio QA'])->assertConflict();
        $this->postJson($url, $imagen)->assertOk()->assertJsonCount(2, 'ordenes')->assertJsonCount(1, 'consumos')->assertJsonPath('consumos.0.precio', 150)->assertJsonPath('consumos.0.cantidad', 1);
        $this->postJson($url, $imagen)->assertOk()->assertJsonCount(1, 'consumos');
        $this->getJson('/api/v1/estudios/agenda')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.nombres', 'PACIENTE SIN IDENTIFICAR')->assertJsonPath('data.0.nombre', 'RADIOGRAFIA QA');
        $this->getJson('/api/v1/estudios/agenda')->assertJsonPath('data.0.origen', 'Emergencias');
        app(AccesoCompartido::class)->shouldReceive('esAdministrador')->andReturnTrue();
        DB::table('estudios')->update(['estado' => 'REALIZADO']);
        $this->getJson('/api/v1/estudios/interpretaciones')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.origen', 'Emergencias');
        DB::table('estudios')->update(['estado' => 'INFORMADO', 'informe' => 'Informe QA']);
        $this->getJson('/api/v1/estudios/interpretaciones/realizadas')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.origen', 'Emergencias');
        $this->getJson('/api/emergencias/solicitudes-estudios?area=laboratorio')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.paciente', 'Paciente sin identificar')->assertJsonPath('data.0.estudios.0.nombre', 'Estudio QA');
        $this->getJson('/api/emergencias/solicitudes-estudios?area=imagenologia')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.estudios.0.regiones.0', 'Region QA');
        $recibir = '/api/emergencias/solicitudes-estudios/'.$laboratorio['id'].'/recibir';
        $this->postJson($recibir)->assertOk();
        $this->postJson($recibir)->assertOk();
        $this->getJson('/api/emergencias/solicitudes-estudios?area=laboratorio')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/emergencias/solicitudes-estudios?area=laboratorio&estado=todas')->assertOk()->assertJsonPath('data.0.estado', 'recibida');
        $this->getJson('/api/emergencias')->assertOk()->assertJsonPath('cuentas.0.ordenes.0.estadoSolicitud', 'recibida')->assertJsonPath('cuentas.0.ordenes.0.estado', 'pendiente');
        $this->assertDatabaseCount('cargos_atencion_emergencia', 1);
        $this->assertDatabaseCount('estudios', 1);
        $this->postJson('/api/emergencias/solicitudes-estudios/'.$imagen['id'].'/recibir')->assertOk();
        $this->assertDatabaseCount('cargos_atencion_emergencia', 1);
    }

    public function test_medico_define_y_actualiza_el_total_con_revision_y_sin_cargos(): void
    {
        $id = $this->cuenta();
        $orden = ['id' => '22222222-2222-4222-8222-222222222222', 'tipo' => 'medicamento', 'titulo' => 'QA', 'totalAdministraciones' => 4];
        $url = "/api/emergencias/$id/orden";
        $this->postJson($url, [...$orden, 'totalAdministraciones' => 0])->assertUnprocessable();
        $this->postJson($url, $orden)->assertOk()->assertJsonPath('ordenes.0.totalAdministraciones', 4);
        $actualizada = [...$orden, 'revision' => 1, 'totalAdministraciones' => 2];
        $this->postJson($url, $actualizada)->assertOk()->assertJsonPath('ordenes.0.revision', 2)->assertJsonPath('ordenes.0.totalAdministraciones', 2);
        $this->postJson($url, $actualizada)->assertOk()->assertJsonCount(1, 'ordenes')->assertJsonCount(1, 'ordenes.0.historial');
        $this->postJson($url, [...$actualizada, 'totalAdministraciones' => 3])->assertConflict();
        $this->assertDatabaseCount('cargos_atencion_emergencia', 0);
    }

    public function test_imagenologia_valida_catalogo_y_revierte_toda_la_orden_si_un_estudio_no_es_valido(): void
    {
        $id = $this->cuenta();
        $this->mock(CatalogoCompartido::class)->shouldReceive('obtener')->andReturn([
            ['id' => 'servicio-1', 'tipo' => 'servicio', 'nombre' => 'RADIOGRAFIA QA', 'precio' => 150],
            ['id' => 'item-1', 'tipo' => 'insumo', 'nombre' => 'GUANTES QA', 'precio' => 5],
        ]);
        $url = "/api/emergencias/$id/orden";
        $base = ['id' => '22222222-2222-4222-8222-222222222222', 'tipo' => 'imagenologia', 'titulo' => 'Estudios QA'];
        $this->postJson($url, $base)->assertUnprocessable();
        $this->postJson($url, [...$base, 'estudios' => [['itemId' => 'servicio-1'], ['itemId' => 'item-1']]])->assertUnprocessable();
        $this->assertDatabaseCount('estudios', 0);
        $this->assertDatabaseCount('cargos_atencion_emergencia', 0);
        $this->assertDatabaseCount('solicitudes_estudios_emergencia', 0);
        $this->getJson('/api/emergencias')->assertJsonCount(0, 'cuentas.0.ordenes')->assertJsonCount(0, 'cuentas.0.consumos');
        $this->postJson($url, [...$base, 'estudios' => [['itemId' => 'servicio-1', 'precio' => 1]]])->assertUnprocessable();
    }

    public function test_varios_estudios_suman_sus_precios_y_no_pueden_aplicarse_de_nuevo_desde_enfermeria(): void
    {
        $id = $this->cuenta();
        $this->mock(CatalogoCompartido::class)->shouldReceive('obtener')->once()->andReturn([
            ['id' => 'servicio-1', 'tipo' => 'servicio', 'nombre' => 'TOMOGRAFIA QA', 'precio' => 350],
            ['id' => 'servicio-2', 'tipo' => 'servicio', 'nombre' => 'ECOGRAFIA QA', 'precio' => 120],
        ]);
        $ordenId = '22222222-2222-4222-8222-222222222222';
        $this->postJson("/api/emergencias/$id/orden", ['id' => $ordenId, 'tipo' => 'imagenologia', 'titulo' => 'Estudios QA',
            'estudios' => [['itemId' => 'servicio-1'], ['itemId' => 'servicio-2']]])->assertOk()->assertJsonCount(2, 'consumos')->assertJsonPath('resumenCobro.subtotal', 470);
        $this->assertDatabaseCount('estudios', 2);
        $this->assertDatabaseCount('estudios_tomografia', 1);
        $this->assertDatabaseCount('estudios_ecografia', 1);
        $this->assertDatabaseCount('cargos_atencion_emergencia', 2);
        $this->getJson('/api/v1/estudios/agenda')->assertOk()->assertJsonCount(2, 'data');
        $this->postJson("/api/emergencias/$id/aplicar-orden", ['ordenId' => $ordenId, 'revision' => 1,
            'registroId' => '33333333-3333-4333-8333-333333333333', 'cantidad' => 1])->assertUnprocessable();
        $this->assertDatabaseCount('cargos_atencion_emergencia', 2);
    }

    public function test_enfermeria_no_aplica_solicitudes_de_laboratorio_como_consumos(): void
    {
        $id = $this->cuenta();
        $ordenId = $this->postJson("/api/emergencias/$id/orden", ['tipo' => 'laboratorio', 'titulo' => 'QA'])->assertOk()->json('ordenes.0.id');
        $this->postJson("/api/emergencias/$id/aplicar-orden", ['ordenId' => $ordenId, 'revision' => 1, 'registroId' => '33333333-3333-4333-8333-333333333333', 'cantidad' => 1])->assertUnprocessable();
        $this->assertDatabaseCount('cargos_atencion_emergencia', 0);
    }

    public function test_requiere_sesion_y_permisos_del_area(): void
    {
        $this->getJson('/api/emergencias/solicitudes-estudios?area=laboratorio')->assertUnauthorized();
        $id = $this->cuenta();
        $ordenId = $this->postJson("/api/emergencias/$id/orden", ['tipo' => 'laboratorio', 'titulo' => 'QA'])->assertOk()->json('ordenes.0.id');
        $acceso = $this->mock(AccesoCompartido::class);
        $acceso->shouldReceive('esAdministrador')->andReturn(false);
        $acceso->shouldReceive('permisos')->andReturn([]);
        $acceso->shouldReceive('exigir')->andThrow(new HttpException(403));
        $this->getJson('/api/emergencias/solicitudes-estudios?area=laboratorio')->assertForbidden();
        $this->postJson("/api/emergencias/solicitudes-estudios/$ordenId/recibir")->assertForbidden();
        $this->postJson("/api/emergencias/$id/orden", ['tipo' => 'medicamento', 'titulo' => 'Orden no autorizada'])->assertForbidden();
        $this->assertDatabaseHas('solicitudes_estudios_emergencia', ['id' => $ordenId, 'estado' => 'pendiente']);
    }

    public function test_indicaciones_generales_se_guardan_y_cumplen_sin_catalogo_ni_cargos(): void
    {
        $id = $this->cuenta();
        $orden = ['id' => '22222222-2222-4222-8222-222222222222', 'tipo' => 'cuidado', 'titulo' => 'Indicación QA', 'indicaciones' => 'Detalle de la indicación QA'];
        $this->postJson("/api/emergencias/$id/orden", $orden)->assertOk()->assertJsonPath('ordenes.0.indicaciones', $orden['indicaciones']);
        $this->postJson("/api/emergencias/$id/orden", $orden)->assertOk()->assertJsonCount(1, 'ordenes');
        $aplicacion = ['ordenId' => $orden['id'], 'revision' => 1, 'registroId' => '33333333-3333-4333-8333-333333333333', 'cantidad' => 1, 'observacion' => 'Cumplida QA'];
        $url = "/api/emergencias/$id/aplicar-orden";
        $this->postJson($url, [...$aplicacion, 'cantidad' => 2])->assertUnprocessable();
        $this->postJson($url, $aplicacion)->assertOk()->assertJsonPath('ordenes.0.estado', 'aplicada')->assertJsonPath('registrosEnfermeria.0.tipo', 'cuidado')->assertJsonPath('registrosEnfermeria.0.observacion', 'Cumplida QA')->assertJsonCount(0, 'consumos');
        $this->postJson($url, $aplicacion)->assertOk()->assertJsonCount(1, 'ordenes.0.aplicaciones')->assertJsonCount(1, 'registrosEnfermeria');
        $this->getJson('/api/emergencias')->assertOk()->assertJsonPath('cuentas.0.ordenes.0.indicaciones', $orden['indicaciones']);
        $this->assertDatabaseCount('cargos_atencion_emergencia', 0);
        $this->mock(AccesoCompartido::class)->shouldReceive('exigir')->andThrow(new HttpException(403));
        $this->postJson("/api/emergencias/$id/orden", [...$orden, 'id' => '44444444-4444-4444-8444-444444444444'])->assertForbidden();
        $this->postJson($url, [...$aplicacion, 'registroId' => '44444444-4444-4444-8444-444444444444'])->assertForbidden();
    }

    public function test_migracion_recupera_solicitudes_pendientes_de_atenciones_activas(): void
    {
        $id = $this->cuenta();
        $orden = ['id' => '22222222-2222-4222-8222-222222222222', 'tipo' => 'laboratorio', 'titulo' => 'Solicitud anterior QA', 'estado' => 'pendiente', 'usuario' => 'Medico QA'];
        DB::table('emergencias')->where('id', $id)->update(['datos_ingreso' => json_encode(['ordenes' => [$orden, [...$orden, 'id' => '33333333-3333-4333-8333-333333333333', 'tipo' => 'imagenologia', 'estado' => 'aplicada']]])]);
        $migracion = require database_path('migrations/2026_12_05_094121_create_solicitudes_estudios_emergencia_table.php');
        $migracion->down();
        $migracion->up();
        $this->assertDatabaseCount('solicitudes_estudios_emergencia', 1);
        $this->assertDatabaseHas('solicitudes_estudios_emergencia', ['id' => $orden['id'], 'area' => 'laboratorio', 'estado' => 'pendiente']);
        $this->assertDatabaseCount('cargos_atencion_emergencia', 0);
    }
}
