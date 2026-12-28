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

class AlergiasInternacionTest extends TestCase
{
    private bool $medico = true;

    private bool $enfermera = false;

    private const ID = '22222222-2222-4222-8222-222222222222';

    private const URL = '/api/internaciones-compartidas/'.self::ID;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
        $this->actingAs(new GenericUser(['id' => '11111111-1111-4111-8111-111111111111', 'nombres' => 'Médica', 'apellidos' => 'de prueba']));
        $this->mock(AccesoCompartido::class, function ($mock): void {
            $mock->shouldReceive('esAdministrador')->andReturn(false);
            $mock->shouldReceive('permisos')->andReturnUsing(fn () => $this->medico ? ['CONSULTAS_ATENDER'] : ($this->enfermera ? ['SIGNOS_VITALES_REGISTRAR'] : []));
            $mock->shouldReceive('exigir')->andReturnUsing(function (string $id, string $permiso): void {
                abort_unless($permiso === 'SIGNOS_VITALES_REGISTRAR' || ($this->medico && $permiso === 'CONSULTAS_ATENDER'), 403);
            });
        });
        Schema::create('internaciones_compartidas', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->json('datos');
            $table->integer('revision');
            $table->string('reserva_activa')->nullable();
            $table->string('ci_activo')->nullable();
            $table->string('cama_activa')->nullable();
            $table->timestamps();
        });
        DB::table('internaciones_compartidas')->insert([
            'id' => self::ID, 'revision' => 1, 'ci_activo' => 'QA123',
            'datos' => json_encode(['estado' => 'confirmada', 'paciente' => 'Paciente QA', 'sala' => '101', 'cama' => 'A', 'antecedentes' => ['alergicos' => 'Antecedente previo conservado']]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function alergia(): array
    {
        return ['estado' => 'con_alergias', 'registros' => [['sustancia' => 'Sustancia de prueba', 'reaccion' => 'Reacción referida', 'gravedad' => 'grave']]];
    }

    public function test_guarda_sustancia_reaccion_gravedad_y_autoria_sin_perder_antecedentes(): void
    {
        $this->patchJson(self::URL, ['revision' => 1, 'alergias' => $this->alergia()])->assertOk()
            ->assertJsonPath('data.revision', 2)->assertJsonPath('data.alergias.registros.0.gravedad', 'grave')
            ->assertJsonPath('data.alergias.registradaPor', 'Médica de prueba')->assertJsonPath('data.antecedentes.alergicos', 'Antecedente previo conservado');
        $this->getJson('/api/internaciones-compartidas')->assertOk()->assertJsonPath('data.0.alergias.registros.0.sustancia', 'Sustancia de prueba');
        $guardado = json_decode(DB::table('internaciones_compartidas')->where('id', self::ID)->value('datos'), true);
        $this->assertSame($this->alergia()['registros'], $guardado['alergias']['registros']);
        $this->assertSame('11111111-1111-4111-8111-111111111111', $guardado['alergias']['usuarioId']);
        $this->assertNotEmpty($guardado['alergias']['registradaEn']);
    }

    public function test_distingue_no_investigado_de_sin_alergias_y_conserva_cambios_anteriores(): void
    {
        $this->getJson('/api/internaciones-compartidas')->assertOk()->assertJsonMissingPath('data.0.alergias');
        $this->patchJson(self::URL, ['revision' => 1, 'alergias' => $this->alergia()])->assertOk();
        $this->patchJson(self::URL, ['revision' => 2, 'alergias' => ['estado' => 'sin_alergias', 'registros' => []]])->assertOk()->assertJsonPath('data.alergias.estado', 'sin_alergias')->assertJsonCount(0, 'data.alergias.registros');
        $this->patchJson(self::URL, ['revision' => 3, 'alergias' => ['estado' => 'no_investigado', 'registros' => []]])->assertOk()->assertJsonPath('data.alergias.estado', 'no_investigado');
        $guardado = json_decode(DB::table('internaciones_compartidas')->where('id', self::ID)->value('datos'), true);
        $this->assertCount(2, $guardado['historialAlergias']);
        $this->assertSame('grave', $guardado['historialAlergias'][0]['registros'][0]['gravedad']);
    }

    public function test_personal_sin_permiso_medico_no_modifica_ni_recibe_datos_de_alergias(): void
    {
        $this->patchJson(self::URL, ['revision' => 1, 'alergias' => $this->alergia()])->assertOk();
        $this->medico = false;
        $this->patchJson(self::URL, ['revision' => 2, 'alergias' => ['estado' => 'sin_alergias', 'registros' => []]])->assertForbidden();
        $this->getJson('/api/internaciones-compartidas')->assertOk()->assertJsonMissingPath('data.0.alergias')->assertJsonMissingPath('data.0.historialAlergias');
        $this->assertDatabaseHas('internaciones_compartidas', ['id' => self::ID, 'revision' => 2]);
    }

    public function test_rechaza_estados_contradictorios_detalles_incompletos_y_autoria_enviada(): void
    {
        $casos = [
            ['estado' => 'con_alergias', 'registros' => []],
            ['estado' => 'sin_alergias', 'registros' => $this->alergia()['registros']],
            ['estado' => 'otro', 'registros' => []],
            ['estado' => 'con_alergias', 'registros' => [['sustancia' => 'Sustancia', 'gravedad' => 'leve']]],
            ['estado' => 'con_alergias', 'registros' => [['sustancia' => 'Sustancia', 'reaccion' => 'Reacción', 'gravedad' => 'otra']]],
            [...$this->alergia(), 'registradaPor' => 'Otra persona'],
        ];
        foreach ($casos as $datos) {
            $this->patchJson(self::URL, ['revision' => 1, 'alergias' => $datos])->assertUnprocessable();
        }
        $this->assertDatabaseHas('internaciones_compartidas', ['id' => self::ID, 'revision' => 1]);
    }

    public function test_enfermeria_consulta_alergias_sin_poder_editarlas_ni_recibir_historial_privado(): void
    {
        $this->patchJson(self::URL, ['revision' => 1, 'alergias' => $this->alergia()])->assertOk();
        $this->medico = false;
        $this->enfermera = true;
        $this->getJson('/api/internaciones-compartidas')->assertOk()->assertJsonPath('data.0.alergias.registros.0.gravedad', 'grave')
            ->assertJsonMissingPath('data.0.alergias.usuarioId')->assertJsonMissingPath('data.0.historialAlergias')->assertJsonMissingPath('data.0.antecedentes');
        $this->patchJson(self::URL, ['revision' => 2, 'alergias' => ['estado' => 'sin_alergias', 'registros' => []]])->assertForbidden();
    }

    private function prepararPerfil(): void
    {
        config(['services.perfil_signos_token' => 'portal-qa']);
        Schema::create('citas', function (Blueprint $t): void {
            $t->id();
            $t->uuid('paciente_id');
        });
        Schema::create('valoraciones_signos_vitales', function (Blueprint $t): void {
            $t->id();
            $t->integer('cita_id');
            $t->json('mediciones');
            $t->timestamps();
        });
        Schema::create('configuracion_signos_vitales', function (Blueprint $t): void {
            $t->string('id');
            $t->string('nombre');
            $t->string('abreviatura');
        });
        Schema::create('atenciones', function (Blueprint $t): void {
            $t->id();
            $t->uuid('paciente_id');
            $t->string('tipo');
            $t->timestamp('iniciada_en');
        });
        Schema::create('emergencias', function (Blueprint $t): void {
            $t->id();
            $t->integer('atencion_id');
            $t->string('codigo_emergencia');
            $t->json('datos_ingreso');
        });
    }

    public function test_el_portal_recibe_la_ultima_alergia_de_su_paciente_sin_identificadores_del_medico(): void
    {
        $this->prepararPerfil();
        $paciente = '55555555-5555-4555-8555-555555555555';
        $alergias = [...$this->alergia(), 'registradaEn' => '2026-12-27T10:00:00-04:00', 'usuarioId' => 'privado', 'registradaPor' => 'Profesional'];
        DB::table('internaciones_compartidas')->where('id', self::ID)->update(['datos' => json_encode(['pacienteId' => $paciente, 'alergias' => $alergias])]);
        $url = '/api/integraciones/portal/pacientes/'.$paciente.'/signos-vitales';
        $this->getJson($url)->assertUnauthorized();
        $this->withToken('portal-qa')->getJson($url)->assertOk()->assertJsonPath('alergias.registros.0.sustancia', 'Sustancia de prueba')->assertJsonMissingPath('alergias.usuarioId')->assertJsonMissingPath('alergias.registradaPor');
        DB::table('internaciones_compartidas')->insert(['id' => '66666666-6666-4666-8666-666666666666', 'revision' => 1, 'datos' => json_encode(['pacienteId' => $paciente, 'alergias' => ['estado' => 'sin_alergias', 'registros' => [], 'registradaEn' => '2026-12-28T10:00:00-04:00']]), 'created_at' => now(), 'updated_at' => now()]);
        $this->withToken('portal-qa')->getJson($url)->assertOk()->assertJsonPath('alergias.estado', 'sin_alergias')->assertJsonCount(0, 'alergias.registros');
        $this->withToken('portal-qa')->getJson('/api/integraciones/portal/pacientes/77777777-7777-4777-8777-777777777777/signos-vitales')->assertOk()->assertJsonPath('alergias.estado', 'no_investigado')->assertJsonCount(0, 'alergias.registros');
    }

    public function test_no_sobrescribe_cambios_de_otra_pc_ni_modifica_un_ingreso_con_alta(): void
    {
        $this->patchJson(self::URL, ['revision' => 1, 'alergias' => $this->alergia()])->assertOk();
        $this->patchJson(self::URL, ['revision' => 1, 'alergias' => ['estado' => 'sin_alergias', 'registros' => []]])->assertConflict();
        $this->patchJson(self::URL, ['revision' => 2, 'estado' => 'alta'])->assertOk();
        $this->patchJson(self::URL, ['revision' => 3, 'alergias' => ['estado' => 'sin_alergias', 'registros' => []]])->assertUnprocessable();
        $this->assertDatabaseHas('internaciones_compartidas', ['id' => self::ID, 'revision' => 3]);
    }
}
