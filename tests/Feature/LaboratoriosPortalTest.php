<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class LaboratoriosPortalTest extends TestCase
{
    private const PACIENTE = '11111111-1111-4111-8111-111111111111';

    private const AJENO = '22222222-2222-4222-8222-222222222222';

    private function preparar(): string
    {
        config(['services.perfil_signos_token' => 'portal-qa']);
        Schema::create('pacientes', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->string('ci');
        });
        DB::table('pacientes')->insert([['id' => self::PACIENTE, 'ci' => '1234567'], ['id' => self::AJENO, 'ci' => '7654321']]);
        (require database_path('migrations/2026_12_23_145215_create_laboratorio_operacion_tables.php'))->up();

        return '/api/integraciones/portal/pacientes/'.self::PACIENTE.'/laboratorios';
    }

    private function orden(?string $paciente = self::PACIENTE, string $ci = '1234567', string $estado = 'completado'): string
    {
        $id = (string) Str::uuid();
        $s = ['pacienteId' => $paciente, 'paciente' => 'Paciente QA', 'ci' => $ci, 'medico' => 'Médico QA', 'fecha' => '2026-12-22T10:00:00Z', 'fechaResultado' => '2026-12-23', 'finalizadoEn' => '2026-12-23T10:00:00Z',
            'observacion' => 'Observación QA', 'tomaMuestra' => ['tomadaEn' => '2026-12-22T12:00:00Z'],
            'estudios' => [['id' => 'bio', 'nombre' => 'Bioquímica', 'notas' => 'Nota QA', 'metodologia' => 'Método QA', 'resultados' => [['id' => 'glucosa', 'parametro' => 'Glucosa', 'valor' => '105', 'unidad' => 'mg/dL', 'referencia' => 'Menor a 140', 'adjuntos' => [['ruta' => 'privado']]]]]]];
        DB::table('laboratorio_solicitudes')->insert(['id' => $id, 'ci' => $ci, 'consulta_id' => 'qa', 'origen' => 'ambulatorio', 'estado' => $estado, 'contenido' => json_encode($s), 'revision' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_el_paciente_recibe_solo_sus_resultados_finalizados_con_fecha_notas_y_metodologia(): void
    {
        $ruta = $this->preparar();
        $id = $this->orden();
        $this->orden(self::PACIENTE, '1234567', 'en_proceso');
        $this->orden(self::PACIENTE, '1234567', 'anulado');
        $this->orden(self::AJENO, '7654321');
        $this->orden(self::AJENO, '1234567');
        $this->withToken('portal-qa')->getJson($ruta.'?ci=7654321')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.solicitudId', $id)->assertJsonPath('data.0.fechaResultado', '2026-12-23')
            ->assertJsonPath('data.0.estudios.0.resultados.0.valor', '105')->assertJsonPath('data.0.estudios.0.notas', 'Nota QA')
            ->assertJsonPath('data.0.estudios.0.metodologia', 'Método QA')->assertJsonMissingPath('data.0.estudios.0.resultados.0.adjuntos')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_historicos_sin_identificador_solo_se_asocian_si_el_ci_es_unico(): void
    {
        $ruta = $this->preparar();
        $id = $this->orden(null);
        $this->withToken('portal-qa')->getJson($ruta)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.solicitudId', $id);
        DB::table('pacientes')->where('id', self::AJENO)->update(['ci' => '1234567']);
        $this->withToken('portal-qa')->getJson($ruta)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_los_resultados_vinculados_se_conservan_aunque_cambie_el_ci_del_paciente(): void
    {
        $ruta = $this->preparar();
        $id = $this->orden();
        DB::table('pacientes')->where('id', self::PACIENTE)->update(['ci' => '8888888']);
        $this->withToken('portal-qa')->getJson($ruta)->assertOk()->assertJsonPath('data.0.solicitudId', $id);
    }

    public function test_exige_token_de_integracion_en_ambas_consultas_y_no_publica_borradores(): void
    {
        $ruta = $this->preparar();
        $this->orden();
        $this->orden(self::AJENO, '7654321');
        $this->orden(self::PACIENTE, '1234567', 'pendiente');
        $this->getJson($ruta)->assertUnauthorized();
        $this->withToken('incorrecto')->getJson('/api/integraciones/portal/laboratorios')->assertUnauthorized();
        $this->withToken('portal-qa')->getJson('/api/integraciones/portal/laboratorios')->assertOk()->assertJsonCount(2, 'data');
        $this->withToken('portal-qa')->getJson('/api/integraciones/portal/pacientes/33333333-3333-4333-8333-333333333333/laboratorios')->assertNotFound();
        config(['services.perfil_signos_token' => '']);
        $this->withToken('portal-qa')->getJson($ruta)->assertUnauthorized();
    }
}
