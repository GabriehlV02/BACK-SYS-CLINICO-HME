<?php

namespace Tests\Feature;

use App\Flows\Pacientes\Services\RegistrarPacienteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PacientePortalTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->prepararReferenciasContablesDePrueba();
    }

    public function test_consulta_por_ci_requiere_la_clave_interna(): void
    {
        config(['services.perfil_signos_token' => 'clave-portal-prueba']);
        $this->getJson('/api/integraciones/portal/pacientes/por-ci?ci=1234567')->assertUnauthorized();
        $this->withToken('incorrecta')->getJson('/api/integraciones/portal/pacientes/por-ci?ci=1234567')->assertUnauthorized();
    }

    public function test_devuelve_solo_la_identidad_del_paciente_solicitado_y_rechaza_pacientes_deshabilitados(): void
    {
        config(['services.perfil_signos_token' => 'clave-portal-prueba']);
        $paciente = app(RegistrarPacienteService::class)->ejecutar([
            'nombres' => 'Ana', 'apellido_paterno' => 'Perez', 'apellido_materno' => 'Lopez',
            'ci' => '1234567', 'fecha_nacimiento' => '1990-01-01', 'genero' => 'Femenino',
            'pais' => 'Bolivia', 'departamento' => 'Cochabamba', 'como_se_entero' => 'Otro',
        ]);

        $this->withToken('clave-portal-prueba')->getJson('/api/integraciones/portal/pacientes/por-ci?ci=1234567')
            ->assertOk()->assertExactJson(['data' => [
                'paciente_clinico_id' => $paciente->id, 'documento' => '1234567',
                'nombres' => 'ANA', 'apellidos' => 'PEREZ LOPEZ',
                'fecha_nacimiento' => '1990-01-01 00:00:00', 'telefono' => null, 'direccion' => '',
            ]])->assertHeader('Cache-Control', 'no-store, private');

        $paciente->registrosAdmision()->update(['habilitado' => false]);
        $this->withToken('clave-portal-prueba')->getJson('/api/integraciones/portal/pacientes/por-ci?ci=1234567')->assertNotFound();
    }

    public function test_ci_desconocido_o_invalido_no_devuelve_pacientes(): void
    {
        config(['services.perfil_signos_token' => 'clave-portal-prueba']);
        $this->withToken('clave-portal-prueba')->getJson('/api/integraciones/portal/pacientes/por-ci?ci=9999999')->assertNotFound();
        $this->withToken('clave-portal-prueba')->getJson('/api/integraciones/portal/pacientes/por-ci?ci=abc')->assertUnprocessable();
    }
}
