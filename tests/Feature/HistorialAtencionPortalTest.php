<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class HistorialAtencionPortalTest extends TestCase
{
    private const PACIENTE = '11111111-1111-4111-8111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.perfil_signos_token' => 'integracion-prueba']);
    }

    public function test_rechaza_el_historial_sin_token_o_con_token_invalido(): void
    {
        $this->getJson($this->ruta())->assertUnauthorized();
        $this->withToken('incorrecto')->getJson($this->ruta())->assertUnauthorized();
        config(['services.perfil_signos_token' => '']);
        $this->withToken('integracion-prueba')->getJson($this->ruta())->assertUnauthorized();
    }

    public function test_une_atenciones_propias_y_excluye_otros_pacientes_citas_futuras_y_cancelaciones(): void
    {
        $this->crearEsquema();
        $otro = (string) Str::uuid();
        DB::table('pacientes')->insert([['id' => self::PACIENTE], ['id' => $otro]]);
        $emergencia = (string) Str::uuid();
        $ajena = (string) Str::uuid();
        DB::table('atenciones')->insert([
            ['id' => $emergencia, 'paciente_id' => self::PACIENTE, 'tipo' => 'emergencia', 'estado' => 'finalizada', 'iniciada_en' => '2026-10-01 10:00:00', 'finalizada_en' => '2026-10-03 12:00:00'],
            ['id' => $ajena, 'paciente_id' => $otro, 'tipo' => 'emergencia', 'estado' => 'en_curso', 'iniciada_en' => '2026-11-29 10:00:00', 'finalizada_en' => null],
            ['id' => (string) Str::uuid(), 'paciente_id' => self::PACIENTE, 'tipo' => 'emergencia', 'estado' => 'cancelada', 'iniciada_en' => '2026-11-29 10:00:00', 'finalizada_en' => null],
        ]);
        DB::table('estancias_atencion')->insert([
            ['id' => (string) Str::uuid(), 'atencion_id' => $emergencia, 'area' => 'EMERGENCIA', 'estado' => 'FINALIZADA', 'ingresada_en' => '2026-10-01 10:00:00', 'egresada_en' => '2026-10-01 12:00:00'],
            ['id' => (string) Str::uuid(), 'atencion_id' => $emergencia, 'area' => 'INTERNACION', 'estado' => 'FINALIZADA', 'ingresada_en' => '2026-10-01 12:00:00', 'egresada_en' => '2026-10-03 12:00:00'],
            ['id' => (string) Str::uuid(), 'atencion_id' => $ajena, 'area' => 'INTERNACION', 'estado' => 'ACTIVA', 'ingresada_en' => '2026-11-29 12:00:00', 'egresada_en' => null],
            ['id' => (string) Str::uuid(), 'atencion_id' => $emergencia, 'area' => 'QUIROFANO', 'estado' => 'CANCELADA', 'ingresada_en' => '2026-11-29 12:00:00', 'egresada_en' => null],
        ]);
        foreach ([1 => 'consulta', 2 => 'reconsulta', 3 => 'consulta', 4 => 'consulta', 5 => 'consulta'] as $id => $tipo) {
            DB::table('citas')->insert(['id' => $id, 'paciente_id' => $id === 5 ? $otro : self::PACIENTE, 'tipo' => $tipo, 'estado' => $id === 4 ? 'cancelada' : 'confirmada', 'doctor' => 'Profesional de prueba', 'especialidad' => 'Consulta externa']);
            if ($id !== 3) {
                DB::table('atenciones_consulta')->insert(['cita_id' => $id, 'created_at' => '2026-11-'.($id + 10).' 10:00:00', 'finalizada_en' => $id === 2 ? null : '2026-11-'.($id + 10).' 11:00:00']);
            }
        }

        $this->withToken('integracion-prueba')->getJson($this->ruta())
            ->assertOk()->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.id', 'cita-2')->assertJsonPath('data.0.tipo', 'reconsulta')
            ->assertJsonPath('data.0.estado', 'en_curso')->assertJsonPath('data.1.tipo', 'consulta')
            ->assertJsonPath('data.2.tipo', 'internacion')->assertJsonPath('data.3.tipo', 'emergencia')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_paciente_sin_visitas_recibe_historial_vacio_y_paciente_inexistente_404(): void
    {
        $this->crearEsquema();
        $this->withToken('integracion-prueba')->getJson($this->ruta())->assertNotFound();
        DB::table('pacientes')->insert(['id' => self::PACIENTE]);

        $this->withToken('integracion-prueba')->getJson($this->ruta())->assertOk()->assertExactJson(['data' => []]);
    }

    private function ruta(): string
    {
        return '/api/integraciones/portal/pacientes/'.self::PACIENTE.'/historial-atenciones';
    }

    private function crearEsquema(): void
    {
        Schema::create('pacientes', fn (Blueprint $table) => $table->uuid('id')->primary());
        Schema::create('atenciones', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('paciente_id');
            $table->string('tipo');
            $table->string('estado');
            $table->timestamp('iniciada_en');
            $table->timestamp('finalizada_en')->nullable();
        });
        Schema::create('estancias_atencion', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('atencion_id');
            $table->string('area');
            $table->string('estado');
            $table->timestamp('ingresada_en');
            $table->timestamp('egresada_en')->nullable();
        });
        Schema::create('citas', function (Blueprint $table): void {
            $table->id();
            $table->uuid('paciente_id');
            $table->string('tipo');
            $table->string('estado');
            $table->string('doctor');
            $table->string('especialidad');
        });
        Schema::create('atenciones_consulta', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('cita_id');
            $table->timestamp('created_at');
            $table->timestamp('finalizada_en')->nullable();
        });
    }
}
