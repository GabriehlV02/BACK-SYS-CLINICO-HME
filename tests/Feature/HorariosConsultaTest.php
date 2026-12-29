<?php

namespace Tests\Feature;

use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HorariosConsultaTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->prepararReferenciasContablesDePrueba();
    }

    private function datos(): array
    {
        $this->withoutMiddleware(VerificarSesionCompartida::class);
        $this->travelTo(Carbon::parse('2026-11-30 07:00', 'America/La_Paz'));
        $medico = $this->prepararAgendaDePrueba();
        DB::connection('usuarios')->table('horarios_profesionales')->where('profesional_id', $medico)->where('dia_semana', '!=', 1)->delete();
        DB::connection('usuarios')->table('horarios_profesionales')->where('profesional_id', $medico)->update(['hora_inicio' => '08:15', 'hora_fin' => '12:15']);
        $paciente = $this->postJson('/api/v1/pacientes', ['nombres' => 'Paciente', 'apellido_paterno' => 'Agenda', 'apellido_materno' => 'Prueba', 'ci' => 'HORARIO-QA', 'fecha_nacimiento' => '1990-01-01', 'genero' => 'Femenino', 'pais' => 'Bolivia', 'departamento' => 'Cochabamba', 'como_se_entero' => 'Otro'])->assertCreated()->json('data.id');

        return ['profesional_id' => $medico, 'paciente_id' => $paciente, 'doctor' => 'Profesional prueba', 'especialidad' => 'General', 'fecha' => '2026-11-30', 'hora' => '08:15', 'estado' => 'por_confirmar'];
    }

    public function test_endpoint_requiere_sesion(): void
    {
        $this->getJson('/api/v1/profesionales/00000000-0000-4000-8000-000000000001/horarios')->assertUnauthorized();
    }

    public function test_lee_horarios_y_guarda_lugar_de_atencion_desde_el_catalogo(): void
    {
        $datos = $this->datos();
        $this->getJson('/api/v1/profesionales/'.$datos['profesional_id'].'/horarios')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.hora_inicio', '08:15');
        $id = $this->postJson('/api/citas', [...$datos, 'consultorio' => 'Nombre manipulado'])->assertCreated()->assertJsonPath('consultorio', 'Consultorio QA 1')->assertJsonPath('consultorioId', 1)->assertJsonPath('sucursalId', 1)->json('id');
        $this->assertDatabaseHas('citas', ['id' => $id, 'consultorio_id' => 1, 'sucursal_id' => 1, 'consultorio' => 'Consultorio QA 1']);
    }

    public function test_no_admite_dias_libres_ni_horas_fuera_del_intervalo_y_el_fin_es_exclusivo(): void
    {
        $datos = $this->datos();
        foreach ([['2026-11-30', '08:00'], ['2026-11-30', '12:15'], ['2026-11-30', '15:00'], ['2026-12-01', '09:00']] as [$fecha, $hora]) {
            $this->postJson('/api/citas', [...$datos, 'fecha' => $fecha, 'hora' => $hora])->assertUnprocessable()->assertJsonValidationErrors('hora');
        }
        $this->assertDatabaseCount('citas', 0);
        $this->postJson('/api/citas', [...$datos, 'hora' => '12:14'])->assertCreated();
    }

    public function test_medico_sin_horario_o_con_sucursal_consultorio_inactivos_no_puede_agendar(): void
    {
        $datos = $this->datos();
        DB::connection('usuarios')->table('consultorios')->update(['activo' => false]);
        $this->postJson('/api/citas', $datos)->assertUnprocessable()->assertJsonValidationErrors('hora');
        DB::connection('usuarios')->table('consultorios')->update(['activo' => true]);
        DB::connection('usuarios')->table('sucursales_inventario')->update(['activo' => false]);
        $this->postJson('/api/citas', $datos)->assertUnprocessable()->assertJsonValidationErrors('hora');
        DB::connection('usuarios')->table('sucursales_inventario')->update(['activo' => true]);
        DB::connection('usuarios')->table('sucursal_usuario')->delete();
        $this->postJson('/api/citas', $datos)->assertUnprocessable()->assertJsonValidationErrors('hora');
        $this->assertDatabaseCount('citas', 0);
    }

    public function test_no_acepta_cambiar_sucursal_o_consultorio_para_eludir_el_horario(): void
    {
        $datos = $this->datos();
        $this->postJson('/api/citas', [...$datos, 'sucursal_id' => 999])->assertUnprocessable()->assertJsonValidationErrors('hora');
        $this->postJson('/api/citas', [...$datos, 'consultorio_id' => 999])->assertUnprocessable()->assertJsonValidationErrors('hora');
        $this->postJson('/api/citas', [...$datos, 'profesional_id' => null, 'doctor' => 'Médico no registrado'])->assertUnprocessable()->assertJsonValidationErrors('profesional_id');
        $this->assertDatabaseCount('citas', 0);
    }
}
