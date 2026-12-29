<?php

namespace Tests\Feature;

use App\Flows\Pacientes\Models\Paciente;
use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PacienteMayusculasTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->prepararReferenciasContablesDePrueba();
    }

    public function test_guarda_en_mayusculas_identidad_domicilio_responsable_y_admision(): void
    {
        $this->withoutMiddleware(VerificarSesionCompartida::class);
        $datos = [
            'nombres' => 'María josé', 'apellido_paterno' => 'Muñoz', 'apellido_materno' => 'péRez',
            'ci' => 'qa-123', 'complemento_ci' => '1b', 'expedido_en' => 'Cochabamba',
            'nit' => null, 'razon_social' => 'Consultorio niño Jesús', 'fecha_nacimiento' => '1990-05-12',
            'telefono' => '+59170000000', 'genero' => 'Femenino', 'ci_con_qr' => true,
            'pais' => 'Bolivia', 'departamento' => 'Cochabamba', 'ciudad' => 'Sacaba',
            'zona_barrio' => 'Villa esperanza', 'direccion_domicilio' => 'Av. América Nº 12',
            'responsable_nombre_completo' => 'Ángela Núñez', 'responsable_ci' => 'resp-456',
            'responsable_telefono' => '+59170000001', 'responsable_parentesco' => 'Tía',
            'como_se_entero' => 'Recomendación', 'observaciones' => 'Atención por la mañana. Trae análisis.',
            'habilitado' => false,
        ];

        $respuesta = $this->postJson('/api/v1/pacientes', $datos);

        $respuesta->assertCreated()->assertJsonPath('data.nombres', 'MARÍA JOSÉ');
        $id = $respuesta->json('data.id');
        $this->assertDatabaseHas('pacientes', [
            'id' => $id, 'nombres' => 'MARÍA JOSÉ', 'apellido_paterno' => 'MUÑOZ', 'apellido_materno' => 'PÉREZ',
            'ci' => 'QA-123', 'complemento_ci' => '1B', 'expedido_en' => 'COCHABAMBA',
            'nit' => null, 'razon_social' => 'CONSULTORIO NIÑO JESÚS',
            'telefono' => '+59170000000', 'genero' => 'FEMENINO', 'ci_con_qr' => true,
            'pais' => 'BOLIVIA', 'departamento' => 'COCHABAMBA', 'ciudad' => 'SACABA',
            'zona_barrio' => 'VILLA ESPERANZA', 'direccion_domicilio' => 'AV. AMÉRICA Nº 12',
        ]);
        $this->assertSame('1990-05-12', Paciente::query()->findOrFail($id)->fecha_nacimiento->toDateString());
        $this->assertDatabaseHas('paciente_responsables', [
            'paciente_id' => $id, 'nombre_completo' => 'ÁNGELA NÚÑEZ', 'ci' => 'RESP-456',
            'telefono' => '+59170000001', 'parentesco' => 'TÍA',
        ]);
        $this->assertDatabaseHas('registros_admision_paciente', [
            'paciente_id' => $id, 'como_se_entero' => 'RECOMENDACIÓN',
            'observaciones' => 'ATENCIÓN POR LA MAÑANA. TRAE ANÁLISIS.', 'habilitado' => false,
        ]);
    }

    public function test_registro_desde_contabilidad_tambien_normaliza_y_rechaza_ci_duplicado_en_minusculas(): void
    {
        config(['services.contable.token' => str_repeat('x', 48)]);
        $datos = ['nombres' => 'ana', 'apellido_paterno' => 'ruiz', 'apellido_materno' => 'peña',
            'ci' => 'ci-qa-789', 'fecha_nacimiento' => '1990-05-12', 'genero' => 'femenino',
            'pais' => 'bolivia', 'departamento' => 'cochabamba', 'como_se_entero' => 'otro'];

        $this->withToken(str_repeat('x', 48))->postJson('/api/integraciones/contable/pacientes', $datos)
            ->assertCreated()->assertJsonPath('data.nombres', 'ANA');
        $this->withToken(str_repeat('x', 48))->postJson('/api/integraciones/contable/pacientes', $datos)
            ->assertUnprocessable()->assertJsonValidationErrors('ci');

        $this->assertDatabaseHas('pacientes', ['ci' => 'CI-QA-789', 'apellido_materno' => 'PEÑA']);
        $this->assertDatabaseCount('pacientes', 1);
        $this->assertDatabaseCount('registros_admision_paciente', 1);
    }
}
