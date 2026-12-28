<?php

namespace Tests\Feature;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Http\Middleware\RegistrarAuditoriaAccion;
use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrdenesInternacionTest extends TestCase
{
    private bool $medico = true;

    private const ID = '22222222-2222-4222-8222-222222222222';

    private const ORDEN = '33333333-3333-4333-8333-333333333333';

    private const URL = '/api/internaciones-compartidas/'.self::ID.'/ordenes';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
        $this->actingAs(new GenericUser(['id' => '11111111-1111-4111-8111-111111111111', 'nombres' => 'Médico', 'apellidos' => 'QA']));
        $this->mock(AccesoCompartido::class, function ($mock): void {
            $mock->shouldReceive('esAdministrador')->andReturn(false);
            $mock->shouldReceive('permisos')->andReturnUsing(fn () => $this->medico ? ['CONSULTAS_ATENDER'] : []);
            $mock->shouldReceive('exigir')->andReturnUsing(function (string $id, string $permiso): void {
                abort_unless($permiso === 'SIGNOS_VITALES_REGISTRAR' || ($this->medico && $permiso === 'CONSULTAS_ATENDER'), 403);
            });
        });
        Schema::create('internaciones_compartidas', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->json('datos');
            $table->integer('revision');
            $table->timestamps();
        });
        DB::table('internaciones_compartidas')->insert([
            'id' => self::ID, 'revision' => 1,
            'datos' => json_encode(['estado' => 'confirmada', 'paciente' => 'Paciente QA', 'sala' => '101', 'cama' => 'A']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function orden(int $revision = 1): array
    {
        return ['revision' => $revision, 'id' => self::ORDEN, 'tipo' => 'medicamentos', 'detalle' => 'Indicación de prueba'];
    }

    public function test_registra_inactiva_y_reactiva_sin_perder_indicacion_ni_historial(): void
    {
        $this->postJson(self::URL, $this->orden())->assertOk()->assertJsonPath('data.ordenesMedicas.0.activa', true);
        $this->patchJson(self::URL.'/'.self::ORDEN, ['revision' => 2, 'activa' => false, 'motivo' => 'Suspensión indicada por el médico'])->assertOk()->assertJsonPath('data.ordenesMedicas.0.activa', false);
        $this->patchJson(self::URL.'/'.self::ORDEN, ['revision' => 3, 'activa' => true, 'motivo' => 'Reinicio tras nueva valoración'])->assertOk()->assertJsonPath('data.ordenesMedicas.0.activa', true);
        $respuesta = $this->getJson('/api/internaciones-compartidas')->assertOk()->assertJsonPath('data.0.revision', 4)->assertJsonCount(1, 'data.0.ordenesMedicas')->assertJsonCount(3, 'data.0.ordenesMedicas.0.historial');
        $this->assertSame('Indicación de prueba', $respuesta->json('data.0.ordenesMedicas.0.detalle'));
        $this->assertSame('Médico QA', $respuesta->json('data.0.ordenesMedicas.0.historial.2.medico'));
        $guardado = json_decode(DB::table('internaciones_compartidas')->where('id', self::ID)->value('datos'), true);
        $this->assertSame('Suspensión indicada por el médico', $guardado['ordenesMedicas'][0]['historial'][1]['motivo']);
        $this->assertFalse($guardado['ordenesMedicas'][0]['historial'][1]['activa']);
    }

    public function test_los_cuatro_tipos_tienen_estado_y_no_se_duplican_al_reintentar(): void
    {
        $revision = 1;
        foreach (['medicamentos', 'laboratorio', 'imagenologia', 'dieta'] as $tipo) {
            $datos = ['revision' => $revision, 'id' => (string) Str::uuid(), 'tipo' => $tipo, 'detalle' => 'Orden '.$tipo];
            $this->postJson(self::URL, $datos)->assertOk();
            $revision++;
            $this->postJson(self::URL, [...$datos, 'revision' => $revision])->assertOk()->assertJsonPath('data.revision', $revision);
        }
        $this->getJson('/api/internaciones-compartidas')->assertOk()->assertJsonCount(4, 'data.0.ordenesMedicas');
    }

    public function test_enfermeria_consulta_las_ordenes_pero_no_cambia_su_estado(): void
    {
        $this->postJson(self::URL, $this->orden())->assertOk();
        $this->medico = false;
        $this->getJson('/api/internaciones-compartidas')->assertOk()->assertJsonPath('data.0.ordenesMedicas.0.activa', true);
        $this->postJson(self::URL, [...$this->orden(2), 'id' => (string) Str::uuid()])->assertForbidden();
        $this->patchJson(self::URL.'/'.self::ORDEN, ['revision' => 2, 'activa' => false, 'motivo' => 'Prueba'])->assertForbidden();
        $this->assertDatabaseHas('internaciones_compartidas', ['id' => self::ID, 'revision' => 2]);
    }

    public function test_rechaza_motivos_vacios_ordenes_ajenas_y_revisiones_antiguas(): void
    {
        $this->postJson(self::URL, $this->orden())->assertOk();
        $this->patchJson(self::URL.'/'.self::ORDEN, ['revision' => 2, 'activa' => false, 'motivo' => ''])->assertUnprocessable()->assertJsonValidationErrors('motivo');
        $this->patchJson(self::URL.'/'.Str::uuid(), ['revision' => 2, 'activa' => false, 'motivo' => 'Prueba'])->assertNotFound();
        $this->patchJson(self::URL.'/'.self::ORDEN, ['revision' => 1, 'activa' => false, 'motivo' => 'Prueba'])->assertConflict();
        $this->patchJson(self::URL.'/'.self::ORDEN, ['revision' => 2, 'activa' => true, 'motivo' => 'Ya estaba activa'])->assertOk()->assertJsonPath('data.revision', 2)->assertJsonCount(1, 'data.ordenesMedicas.0.historial');
        $this->assertDatabaseHas('internaciones_compartidas', ['id' => self::ID, 'revision' => 2]);
    }

    public function test_no_modifica_ordenes_al_dar_el_alta_y_valida_el_tipo(): void
    {
        $this->postJson(self::URL, [...$this->orden(), 'tipo' => 'otro'])->assertUnprocessable()->assertJsonValidationErrors('tipo');
        $this->postJson(self::URL, $this->orden())->assertOk();
        $datos = json_decode(DB::table('internaciones_compartidas')->where('id', self::ID)->value('datos'), true);
        DB::table('internaciones_compartidas')->where('id', self::ID)->update(['datos' => json_encode([...$datos, 'estado' => 'alta'])]);
        $this->patchJson(self::URL.'/'.self::ORDEN, ['revision' => 2, 'activa' => false, 'motivo' => 'Prueba'])->assertUnprocessable();
        $this->postJson(self::URL, [...$this->orden(2), 'id' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertDatabaseHas('internaciones_compartidas', ['id' => self::ID, 'revision' => 2]);
    }
}
