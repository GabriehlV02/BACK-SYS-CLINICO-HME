<?php

namespace Tests\Feature;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Http\Middleware\RegistrarAuditoriaAccion;
use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ConsultaLaboratorioTest extends TestCase
{
    private function preparar(): array
    {
        $db = DB::connection();
        $db->statement('CREATE TABLE pacientes (id text primary key, nombres text, apellido_paterno text, apellido_materno text, ci text)');
        $db->statement('CREATE TABLE citas (id integer primary key, paciente_id text, profesional_id text, doctor text, estado text)');
        (require database_path('migrations/2026_11_13_140000_create_atenciones_consulta_table.php'))->up();
        (require database_path('migrations/2026_12_23_145215_create_laboratorio_operacion_tables.php'))->up();
        (require database_path('migrations/2026_12_28_081537_create_prescripciones_consulta_tables.php'))->up();
        $this->withoutMiddleware([VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
        $this->actingAs(new GenericUser(['id' => 'qa-medico']));
        $this->mock(AccesoCompartido::class, fn ($mock) => $mock->shouldReceive('esAdministrador')->andReturnTrue());
        $paciente = (string) Str::uuid();
        DB::table('pacientes')->insert(['id' => $paciente, 'nombres' => 'Prueba', 'apellido_paterno' => 'Consulta', 'apellido_materno' => 'QA', 'ci' => 'LAB-CONSULTA-QA']);
        $cita = DB::table('citas')->insertGetId(['paciente_id' => $paciente, 'doctor' => 'Medico QA', 'estado' => 'confirmada']);
        $datos = ['version' => null, 'finalizar' => false, 'contenido' => ['motivo' => 'Control', 'enfermedadActual' => '', 'examenFisico' => '', 'antecedentes' => '', 'notas' => '', 'diagnosticos' => [], 'revision' => [], 'ordenes' => []], 'solicitudLaboratorio' => ['id' => (string) Str::uuid(), 'estudios' => [['id' => 'servicio-1', 'nombre' => 'Hemograma']]]];

        return ['/api/v1/citas/'.$cita.'/atencion', $datos, $paciente];
    }

    public function test_solicita_laboratorio_y_guarda_historia_en_la_misma_operacion_sin_duplicar(): void
    {
        [$url, $datos, $paciente] = $this->preparar();
        $respuesta = $this->putJson($url, $datos)->assertOk()->assertJsonPath('data.contenido.documentos.ordenes.0.tipo', 'Laboratorio')->json('data');
        $this->getJson('/api/v1/laboratorio/solicitudes')->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseHas('prescripciones_consulta', ['paciente_id' => $paciente, 'nombre' => 'Hemograma', 'item_ref' => 'servicio-1']);
        $datos['version'] = $respuesta['version'];
        $datos['contenido'] = $respuesta['contenido'];
        $this->putJson($url, $datos)->assertOk()->assertJsonCount(1, 'data.contenido.documentos.ordenes');
        $this->assertDatabaseCount('laboratorio_solicitudes', 0);
        $this->assertDatabaseCount('prescripciones_consulta', 1);
        $this->putJson($url, $datos)->assertConflict();
        $this->assertDatabaseCount('laboratorio_solicitudes', 0);
        $this->assertDatabaseCount('prescripciones_consulta', 1);
    }

    public function test_una_prescripcion_invalida_no_guarda_la_consulta(): void
    {
        [$url, $datos] = $this->preparar();
        $datos['solicitudLaboratorio']['estudios'][0]['nombre'] = str_repeat('x', 181);
        $this->putJson($url, $datos)->assertUnprocessable();
        $this->assertDatabaseCount('atenciones_consulta', 0);
        $this->assertDatabaseCount('laboratorio_solicitudes', 0);
    }

    public function test_las_tres_prescripciones_quedan_pendientes_y_retirarlas_las_inactiva(): void
    {
        [$url, $datos] = $this->preparar();
        $datos['contenido']['documentos']['ordenes'] = [
            ['tipo' => 'Imagenología', 'detalle' => 'Radiografia de torax', 'estudios' => [['id' => 'servicio-2', 'nombre' => 'Radiografia de torax']]],
            ['tipo' => 'Medicamento', 'detalle' => 'Medicamento QA', 'itemId' => 'item-3', 'cantidad' => 10],
        ];
        $respuesta = $this->putJson($url, $datos)->assertOk()->json('data');
        $this->assertDatabaseCount('prescripciones_consulta', 3);
        $this->assertDatabaseCount('laboratorio_solicitudes', 0);
        unset($datos['solicitudLaboratorio']);
        $datos['version'] = $respuesta['version'];
        $datos['contenido']['documentos']['ordenes'] = [];
        $this->putJson($url, $datos)->assertOk();
        $this->assertSame(0, DB::table('prescripciones_consulta')->where('activa', true)->count());
        $this->assertDatabaseCount('laboratorio_solicitudes', 0);
    }

    public function test_una_consulta_finalizada_o_sin_permiso_no_puede_solicitar_estudios(): void
    {
        [$url, $datos] = $this->preparar();
        $finalizar = $datos;
        unset($finalizar['solicitudLaboratorio']);
        $finalizar['finalizar'] = true;
        $respuesta = $this->putJson($url, $finalizar)->assertOk()->json('data');
        $datos['version'] = $respuesta['version'];
        $this->putJson($url, $datos)->assertConflict();
        $this->assertDatabaseCount('laboratorio_solicitudes', 0);
        $this->mock(AccesoCompartido::class, function ($mock): void {
            $mock->shouldReceive('esAdministrador')->andReturnFalse();
            $mock->shouldReceive('permisos')->andReturn(['CONSULTORIO_VER']);
        });
        $this->putJson($url, $datos)->assertForbidden();
    }
}
