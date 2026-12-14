<?php

namespace Tests\Feature;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Http\Middleware\RegistrarAuditoriaAccion;
use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FarmaciaDescargosTest extends TestCase
{
    private const URL = '/api/v1/farmacia/descargos/historicos';

    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_12_14_103218_create_farmacia_descargos_historicos_table.php'))->up();
        $this->withoutMiddleware([VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
        $this->actingAs(new GenericUser(['id' => '11111111-1111-4111-8111-111111111111']));
        $this->mock(AccesoCompartido::class, function ($mock): void {
            $mock->shouldReceive('esAdministrador')->andReturn(true);
        });
        $this->freezeTime();
    }

    private function registro(string $id = 'receta-uno'): array
    {
        return [
            'id' => $id, 'codigo' => 'DESC-'.$id, 'estado' => 'recibido',
            'paciente' => 'Paciente histórico', 'ci' => '12345', 'medico' => 'Médico original',
            'fecha' => '2026-12-01', 'responsable' => 'Farmacia original', 'fechaEstado' => '2026-12-01T15:00:00-04:00',
            'medicamentos' => [['id' => 'producto-uno', 'nombre' => 'Gasa', 'codigo' => 'GAS', 'cantidad' => '2', 'dosis' => null, 'frecuencia' => null, 'via' => null]],
        ];
    }

    public function test_importa_un_historial_compartido_sin_generar_solicitudes_ni_cambiar_existencias(): void
    {
        Schema::connection('usuarios')->create('existencias_lote', function (Blueprint $table): void {
            $table->id();
            $table->integer('cantidad');
        });
        DB::connection('usuarios')->table('existencias_lote')->insert(['id' => 1, 'cantidad' => 10]);
        $this->postJson(self::URL, ['registros' => [$this->registro()]])->assertOk()->assertJsonPath('importados', 1);
        $this->actingAs(new GenericUser(['id' => '22222222-2222-4222-8222-222222222222']));
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.0.responsable', 'Farmacia original')->assertJsonPath('data.0.medicamentos.0.nombre', 'Gasa');
        $this->assertDatabaseHas('farmacia_descargos_historicos', ['id' => 'receta-uno', 'importado_por' => '11111111-1111-4111-8111-111111111111']);
        $this->assertDatabaseCount('clinico_solicitudes_insumos', 0, 'usuarios');
        $this->assertDatabaseHas('existencias_lote', ['id' => 1, 'cantidad' => 10], 'usuarios');
    }

    public function test_reintentar_no_duplica_ni_sobrescribe_un_historial_distinto(): void
    {
        $registro = $this->registro();
        $this->postJson(self::URL, ['registros' => [$registro]])->assertOk();
        $this->postJson(self::URL, ['registros' => [$registro]])->assertOk()->assertJsonPath('importados', 0)->assertJsonPath('existentes', 1);
        $registro['estado'] = 'anulado';
        $this->postJson(self::URL, ['registros' => [$registro]])->assertOk()->assertJsonPath('conflictos.0', 'receta-uno');
        $this->assertDatabaseCount('farmacia_descargos_historicos', 1);
        $this->getJson(self::URL)->assertJsonPath('data.0.estado', 'recibido');
    }

    public function test_importa_anulaciones_sin_inventar_fechas_o_responsables(): void
    {
        $registro = $this->registro();
        $registro['estado'] = 'anulado';
        $registro['fechaEstado'] = null;
        $registro['responsable'] = null;
        $this->postJson(self::URL, ['registros' => [$registro]])->assertOk();
        $this->getJson(self::URL)->assertJsonPath('data.0.estado', 'anulado')->assertJsonPath('data.0.fechaEstado', null)->assertJsonPath('data.0.responsable', null);
    }

    public function test_rechaza_pendientes_identificadores_duplicados_y_campos_no_permitidos(): void
    {
        $registro = $this->registro();
        $registro['estado'] = 'pendiente';
        $registro['importado_por'] = 'otro';
        $this->postJson(self::URL, ['registros' => [$registro]])->assertUnprocessable()->assertJsonValidationErrors(['registros.0', 'registros.0.estado']);
        $this->postJson(self::URL, ['registros' => [$this->registro(), $this->registro()]])->assertUnprocessable()->assertJsonValidationErrors('registros.0.id');
        $this->assertDatabaseCount('farmacia_descargos_historicos', 0);
    }

    public function test_rechaza_fechas_invalidas_futuras_y_productos_incompletos(): void
    {
        $registro = $this->registro();
        $registro['fechaEstado'] = 'sin fecha';
        $registro['medicamentos'][0]['nombre'] = '';
        $this->postJson(self::URL, ['registros' => [$registro]])->assertUnprocessable()->assertJsonValidationErrors(['registros.0.fechaEstado', 'registros.0.medicamentos.0.nombre']);
        $registro = $this->registro();
        $registro['fechaEstado'] = now()->addDay()->toIso8601String();
        $this->postJson(self::URL, ['registros' => [$registro]])->assertUnprocessable()->assertJsonValidationErrors('registros.0.fechaEstado');
    }

    public function test_requiere_sesion(): void
    {
        $this->app->instance(AccesoCompartido::class, new AccesoCompartido);
        $this->withMiddleware(VerificarSesionCompartida::class);
        $this->getJson(self::URL)->assertUnauthorized();
        $this->postJson(self::URL, ['registros' => [$this->registro()]])->assertUnauthorized();
    }

    public function test_requiere_permiso_de_farmacia(): void
    {
        $this->mock(AccesoCompartido::class, function ($mock): void {
            $mock->shouldReceive('esAdministrador')->andReturn(false);
            $mock->shouldReceive('exigir')->with('11111111-1111-4111-8111-111111111111', 'FARMACIA_GESTIONAR')->andReturnUsing(fn () => abort(403));
        });
        $this->getJson(self::URL)->assertForbidden();
        $this->postJson(self::URL, ['registros' => [$this->registro()]])->assertForbidden();
        $this->getJson('/api/v1/farmacia/reportes/descargos?fecha_desde=2026-12-01&fecha_hasta=2026-12-01')->assertForbidden();
    }

    public function test_reporte_combina_dispensaciones_e_historicos_y_excluye_anulados_y_fechas_ajenas(): void
    {
        $this->postJson(self::URL, ['registros' => [$this->registro()]])->assertOk();
        $anulado = $this->registro('anulada');
        $anulado['estado'] = 'anulado';
        $this->postJson(self::URL, ['registros' => [$anulado]])->assertOk();
        Schema::connection('usuarios')->table('clinico_solicitudes_insumos', function (Blueprint $table): void {
            $table->string('estado')->default('pendiente');
            $table->uuid('dispensado_por')->nullable();
            $table->timestamp('dispensado_en')->nullable();
            $table->json('detalles');
            $table->json('pacientes');
        });
        Schema::connection('usuarios')->create('usuarios_sistema', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('nombres');
            $table->string('apellidos')->nullable();
        });
        DB::connection('usuarios')->table('usuarios_sistema')->insert(['id' => '11111111-1111-4111-8111-111111111111', 'nombres' => 'Farmacia', 'apellidos' => 'Actual']);
        $datos = ['estado' => 'dispensada', 'dispensado_por' => '11111111-1111-4111-8111-111111111111', 'dispensado_en' => '2026-12-01 23:59:59', 'detalles' => json_encode([['item_id' => 1, 'nombre' => 'Jeringa', 'cantidad' => 3]]), 'pacientes' => '["Paciente actual"]'];
        foreach (['11111111-1111-4111-8111-111111111111' => 'dispensada', '22222222-2222-4222-8222-222222222222' => 'anulada'] as $id => $estado) {
            DB::connection('usuarios')->table('clinico_solicitudes_insumos')->insert([...$datos, 'id' => $id, 'estado' => $estado]);
        }
        DB::connection('usuarios')->table('clinico_solicitudes_insumos')->insert([...$datos, 'id' => '33333333-3333-4333-8333-333333333333', 'dispensado_en' => '2026-12-02 00:00:00']);
        $this->app->instance(AccesoCompartido::class, new class extends AccesoCompartido
        {
            public function esAdministrador(string $usuarioId): bool
            {
                return true;
            }
        });
        $respuesta = $this->getJson('/api/v1/farmacia/reportes/descargos?fecha_desde=2026-12-01&fecha_hasta=2026-12-01')->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame(['Farmacia Actual', 'Farmacia original'], $respuesta->json('data.*.responsable'));
        $this->assertSame(['solicitud', 'historico'], $respuesta->json('data.*.origen'));
        $this->getJson('/api/v1/farmacia/reportes/descargos?fecha_desde=2026-12-02&fecha_hasta=2026-12-01')->assertUnprocessable();
        $this->getJson('/api/v1/farmacia/reportes/descargos?fecha_desde=2020-01-01&fecha_hasta=2026-12-01')->assertUnprocessable();
    }
}
