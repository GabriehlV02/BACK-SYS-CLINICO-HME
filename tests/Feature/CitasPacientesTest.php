<?php

namespace Tests\Feature;

use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CitasPacientesTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->prepararReferenciasContablesDePrueba();
    }

    private function datos(): array
    {
        $this->travelTo(Carbon::parse('2026-10-30 07:00', 'America/La_Paz'));
        $this->prepararAgendaDePrueba();
        $this->withoutMiddleware(VerificarSesionCompartida::class);
        $paciente = $this->postJson('/api/v1/pacientes', ['nombres' => 'Prueba', 'apellido_paterno' => 'Cita', 'apellido_materno' => 'Clinica', 'ci' => 'CITA-123', 'fecha_nacimiento' => '1990-01-01', 'genero' => 'Femenino', 'pais' => 'Bolivia', 'departamento' => 'Cochabamba', 'como_se_entero' => 'Otro'])->assertCreated()->json('data.id');

        return ['paciente_id' => $paciente, 'doctor' => 'Profesional prueba', 'especialidad' => 'Medicina general', 'consultorio' => 'Consultorio prueba', 'fecha' => '2026-11-01', 'hora' => '08:00', 'estado' => 'confirmada'];
    }

    public function test_cita_conserva_la_referencia_y_lee_la_identidad_del_paciente(): void
    {
        $datos = $this->datos();
        $id = $this->postJson('/api/citas', [...$datos, 'paciente' => 'Nombre manipulado'])->assertCreated()->assertJsonPath('paciente', 'PRUEBA CITA CLINICA')->json('id');
        $this->getJson('/api/citas')->assertOk()->assertJsonPath('0.pacienteId', $datos['paciente_id']);
        $this->assertDatabaseHas('citas', ['id' => $id, 'paciente_id' => $datos['paciente_id']]);
        $this->assertDatabaseCount('pacientes', 1);
    }

    public function test_horario_ocupado_se_libera_al_cancelar(): void
    {
        $datos = $this->datos();
        $id = $this->postJson('/api/citas', $datos)->assertCreated()->json('id');
        $this->postJson('/api/citas', $datos)->assertUnprocessable()->assertJsonValidationErrors('hora');
        $this->patchJson('/api/citas/'.$id.'/estado', ['estado' => 'cancelada'])->assertOk();
        $this->postJson('/api/citas', $datos)->assertCreated();
        $this->assertDatabaseCount('citas', 2);
    }

    public function test_no_admite_paciente_inexistente(): void
    {
        $datos = $this->datos();
        $this->postJson('/api/citas', [...$datos, 'paciente_id' => '00000000-0000-4000-8000-000000000000'])->assertUnprocessable()->assertJsonValidationErrors('paciente_id');
        $this->assertDatabaseCount('citas', 0);
    }

    public function test_citas_requieren_sesion(): void
    {
        $this->getJson('/api/citas')->assertUnauthorized();
        $this->postJson('/api/citas', [])->assertUnauthorized();
    }

    public function test_reconsulta_se_vincula_a_la_cita_original(): void
    {
        $datos = $this->datos();
        $origen = $this->postJson('/api/citas', $datos)->assertCreated()->json('id');
        $reconsulta = $this->postJson('/api/citas', [...$datos, 'fecha' => '2026-11-02', 'estado' => 'por_confirmar', 'tipo' => 'reconsulta', 'cita_origen_id' => $origen])
            ->assertCreated()->assertJsonPath('tipo', 'reconsulta')->assertJsonPath('citaOrigenId', (int) $origen)->json('id');
        $this->assertDatabaseHas('citas', ['id' => $reconsulta, 'cita_origen_id' => $origen, 'tipo' => 'reconsulta', 'paciente_id' => $datos['paciente_id']]);
        $this->postJson('/api/citas', [...$datos, 'fecha' => '2026-10-31', 'tipo' => 'reconsulta', 'cita_origen_id' => $origen])->assertUnprocessable()->assertJsonValidationErrors('cita_origen_id');
        $this->postJson('/api/citas', [...$datos, 'fecha' => '2026-11-03', 'tipo' => 'reconsulta'])->assertUnprocessable()->assertJsonValidationErrors('cita_origen_id');
    }

    public function test_rechaza_dias_y_horas_pasadas_incluso_si_el_reloj_del_servidor_esta_en_utc(): void
    {
        $datos = $this->datos();
        config(['app.timezone' => 'UTC']);
        $this->travelTo(Carbon::parse('2026-11-30 13:15:00', 'America/La_Paz'));
        foreach ([['2026-11-29', '18:00'], ['2026-11-30', '13:00'], ['2026-11-30', '13:15']] as [$fecha, $hora]) {
            $this->postJson('/api/citas', [...$datos, 'fecha' => $fecha, 'hora' => $hora])
                ->assertUnprocessable()->assertJsonValidationErrors('hora')->assertJsonPath('errors.hora.0', 'Selecciona una fecha y hora futura.');
        }
        $this->assertDatabaseCount('citas', 0);
        $this->postJson('/api/citas', [...$datos, 'fecha' => '2026-11-30', 'hora' => '13:16'])->assertCreated();
        $this->assertDatabaseCount('citas', 1);
    }

    public function test_medico_no_puede_tener_dos_citas_a_la_misma_hora_aunque_cambie_el_consultorio(): void
    {
        $datos = $this->datos();
        $profesional = '00000000-0000-4000-8000-000000000010';
        $this->prepararAgendaDePrueba('Doctora', 'Prueba', $profesional);
        $this->prepararAgendaDePrueba('Otro', 'profesional');
        $datos = [...$datos, 'profesional_id' => $profesional];
        $id = $this->postJson('/api/citas', $datos)->assertCreated()->json('id');
        $this->postJson('/api/citas', [...$datos, 'consultorio' => 'Consultorio diferente'])
            ->assertUnprocessable()->assertJsonValidationErrors('hora')->assertJsonPath('errors.hora.0', 'El médico ya tiene una cita en ese horario. Selecciona otra hora.');
        $this->assertDatabaseCount('citas', 1);
        $this->postJson('/api/citas', [...$datos, 'profesional_id' => null, 'doctor' => 'Otro profesional', 'consultorio' => 'Otro consultorio'])->assertCreated();
        $this->patchJson('/api/citas/'.$id.'/estado', ['estado' => 'cancelada'])->assertOk();
        $this->postJson('/api/citas', [...$datos, 'consultorio' => 'Consultorio diferente'])->assertCreated();
        $this->assertDatabaseCount('citas', 3);
    }

    public function test_reserva_anterior_sin_id_de_profesional_tambien_bloquea_al_medico(): void
    {
        $datos = $this->datos();
        $this->postJson('/api/citas', $datos)->assertCreated();
        $this->postJson('/api/citas', [...$datos, 'doctor' => '  PROFESIONAL PRUEBA  ', 'consultorio' => 'Consultorio diferente'])
            ->assertUnprocessable()->assertJsonValidationErrors('hora');
        $this->assertDatabaseCount('citas', 1);
    }
}
