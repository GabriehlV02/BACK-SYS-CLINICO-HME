<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class HistorialMedicionesPortalTest extends TestCase
{
    private const PACIENTE = '11111111-1111-4111-8111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.perfil_signos_token' => 'token-prueba']);
    }

    public function test_historial_exige_token_de_integracion_valido(): void
    {
        $this->getJson($this->ruta())->assertUnauthorized();
        $this->withToken('invalido')->getJson($this->ruta())->assertUnauthorized();
        config(['services.perfil_signos_token' => '']);
        $this->withToken('token-prueba')->getJson($this->ruta())->assertUnauthorized();
    }

    public function test_reune_mediciones_de_consultas_y_emergencias_sin_exponer_otro_paciente_ni_observaciones(): void
    {
        $this->crearEsquema();
        DB::table('citas')->insert([['id' => 1, 'paciente_id' => self::PACIENTE], ['id' => 2, 'paciente_id' => '22222222-2222-4222-8222-222222222222']]);
        foreach ([1 => '70', 2 => '999'] as $cita => $peso) {
            DB::table('valoraciones_signos_vitales')->insert(['id' => $cita, 'cita_id' => $cita, 'mediciones' => json_encode([['id' => 'peso', 'nombre' => 'Peso', 'unidad' => 'kg', 'valor' => $peso]]), 'created_at' => '2026-11-02 10:00:00']);
        }
        DB::table('atenciones')->insert(['id' => 'atencion-propia', 'paciente_id' => self::PACIENTE, 'tipo' => 'emergencia', 'iniciada_en' => '2026-11-01 09:00:00']);
        DB::table('emergencias')->insert(['id' => 'emergencia-propia', 'atencion_id' => 'atencion-propia', 'codigo_emergencia' => 'EM-1', 'datos_ingreso' => json_encode(['signos' => [['id' => 'toma-1', 'fecha' => '2026-11-01 09:00:00', 'observacion' => 'Nota interna', 'mediciones' => [['id' => 'altura', 'nombre' => 'Altura', 'unidad' => 'cm', 'valor' => '175']]]]])]);

        $this->withToken('token-prueba')->getJson($this->ruta())->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.servicio', 'Emergencias')->assertJsonPath('data.0.valores.0.valor', '175')
            ->assertJsonPath('data.1.valores.0.valor', '70')->assertJsonMissingPath('data.0.observacion')
            ->assertJsonMissingPath('data.0.contexto')->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_no_inventa_mediciones_si_el_paciente_no_tiene_registros(): void
    {
        $this->crearEsquema();

        $this->withToken('token-prueba')->getJson($this->ruta())->assertOk()->assertExactJson(['data' => []]);
    }

    private function ruta(): string
    {
        return '/api/integraciones/portal/pacientes/'.self::PACIENTE.'/historial-mediciones';
    }

    private function crearEsquema(): void
    {
        Schema::create('citas', function (Blueprint $table): void {
            $table->id();
            $table->uuid('paciente_id');
        });
        Schema::create('valoraciones_signos_vitales', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('cita_id');
            $table->json('mediciones');
            $table->timestamp('created_at');
        });
        Schema::create('configuracion_signos_vitales', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('nombre');
            $table->string('abreviatura');
        });
        Schema::create('atenciones', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->uuid('paciente_id');
            $table->string('tipo');
            $table->timestamp('iniciada_en');
        });
        Schema::create('emergencias', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('atencion_id');
            $table->string('codigo_emergencia');
            $table->json('datos_ingreso');
        });
    }
}
