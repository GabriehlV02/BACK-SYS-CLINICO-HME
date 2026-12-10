<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EstudiosPacientePortalTest extends TestCase
{
    private const PACIENTE = '11111111-1111-4111-8111-111111111111';

    private const ESTUDIO = '22222222-2222-4222-8222-222222222222';

    private function preparar(): string
    {
        config(['services.perfil_signos_token' => 'portal-qa']);
        Schema::create('pacientes', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            foreach (['nombres', 'apellido_paterno', 'apellido_materno', 'ci'] as $campo) {
                $t->string($campo);
            }
        });
        Schema::create('estudios', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->uuid('paciente_id');
            foreach (['tipo', 'estado', 'nombre', 'codigo'] as $campo) {
                $t->string($campo);
            }
            $t->timestamp('realizado_en')->nullable();
            $t->timestamp('solicitado_en');
            $t->text('informe')->nullable();
        });
        Schema::create('estudios_radiografia', function (Blueprint $t): void {
            $t->uuid('estudio_id');
            $t->text('archivos')->nullable();
            $t->text('contenido')->nullable();
        });
        DB::table('pacientes')->insert(['id' => self::PACIENTE, 'nombres' => 'Paciente QA', 'apellido_paterno' => '', 'apellido_materno' => '', 'ci' => '1234567']);
        $base = ['paciente_id' => self::PACIENTE, 'tipo' => 'RADIOGRAFIA', 'estado' => 'REALIZADO', 'nombre' => 'RADIOGRAFIA QA', 'codigo' => 'EST-QA', 'solicitado_en' => '2026-12-09 12:00:00', 'realizado_en' => '2026-12-09 12:30:00'];
        DB::table('estudios')->insert([['id' => self::ESTUDIO, ...$base], ['id' => '33333333-3333-4333-8333-333333333333', ...$base, 'estado' => 'SOLICITADO'], ['id' => '44444444-4444-4444-8444-444444444444', ...$base, 'paciente_id' => '55555555-5555-4555-8555-555555555555']]);
        DB::table('estudios_radiografia')->insert(['estudio_id' => self::ESTUDIO, 'archivos' => json_encode([['tipo' => 'imagen', 'ruta' => 'estudios/qa.png', 'nombre' => 'qa.png', 'mime' => 'image/png']])]);

        return '/api/integraciones/portal/pacientes/'.self::PACIENTE.'/estudios';
    }

    public function test_lista_solo_los_estudios_realizados_del_paciente_sin_exponer_rutas_de_archivos(): void
    {
        $url = $this->preparar();
        $this->getJson($url)->assertUnauthorized();
        $this->withToken('portal-qa')->getJson($url)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', self::ESTUDIO)->assertJsonPath('data.0.archivoDisponible', true)
            ->assertJsonMissingPath('data.0.archivos')->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_archivo_e_informe_respetan_el_paciente_y_requieren_token_de_integracion(): void
    {
        $url = $this->preparar().'/'.self::ESTUDIO;
        Storage::fake('local');
        Storage::disk('local')->put('estudios/qa.png', 'IMAGEN-QA');
        Storage::disk('local')->put('estudios/informe.pdf', 'INFORME-QA');
        DB::table('estudios')->where('id', self::ESTUDIO)->update(['informe' => json_encode(['ruta' => 'estudios/informe.pdf', 'nombre' => 'informe.pdf'])]);
        $this->get($url.'/archivo')->assertUnauthorized();
        $respuesta = $this->withToken('portal-qa')->get($url.'/archivo')->assertOk();
        $this->assertSame('IMAGEN-QA', $respuesta->streamedContent());
        $this->assertSame('INFORME-QA', $this->withToken('portal-qa')->get($url.'/informe')->assertOk()->streamedContent());
        $this->withToken('portal-qa')->get(str_replace(self::PACIENTE, '55555555-5555-4555-8555-555555555555', $url).'/archivo')->assertNotFound();
    }
}
