<?php

namespace Tests\Feature;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AtencionConsultaTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->prepararReferenciasContablesDePrueba();
    }

    public function test_atencion_exige_sesion(): void
    {
        $this->getJson('/api/v1/citas/registro-atencion')->assertUnauthorized();
        $this->postJson('/api/v1/citas/1/atencion/iniciar')->assertUnauthorized();
        $this->getJson('/api/v1/citas/1/atencion')->assertUnauthorized();
        $this->putJson('/api/v1/citas/1/atencion', [])->assertUnauthorized();
        $this->getJson('/api/v1/citas/1/historial')->assertUnauthorized();
    }

    private function prepararRegistroDeAtencion(): array
    {
        $this->travelTo(Carbon::parse('2026-12-04 10:00', 'America/La_Paz'));
        $medico = $this->prepararAgendaDePrueba('Medico', 'Uno');
        $otro = $this->prepararAgendaDePrueba('Medico', 'Dos');
        $this->withoutMiddleware(VerificarSesionCompartida::class);
        $this->actingAs(new GenericUser(['id' => '00000000-0000-4000-8000-000000000001']));
        $paciente = $this->postJson('/api/v1/pacientes', ['nombres' => 'Prueba', 'apellido_paterno' => 'Registro', 'apellido_materno' => 'Atencion', 'ci' => 'REGISTRO-QA', 'fecha_nacimiento' => '1990-01-01', 'genero' => 'Femenino', 'pais' => 'Bolivia', 'departamento' => 'Cochabamba', 'como_se_entero' => 'Otro'])->assertCreated()->json('data.id');
        $ids = [];
        foreach ([[$medico, '2026-11-10', true], [$otro, '2026-12-03', true], [$medico, '2026-12-04', false]] as [$profesional, $fecha, $finalizada]) {
            $id = DB::table('citas')->insertGetId(['paciente_id' => $paciente, 'profesional_id' => $profesional, 'doctor' => $profesional === $medico ? 'Medico Uno' : 'Medico Dos', 'especialidad' => 'General', 'consultorio' => 'Consultorio QA', 'fecha' => $fecha, 'hora' => '09:00', 'estado' => 'confirmada', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('atenciones_consulta')->insert(['cita_id' => $id, 'registrado_por' => auth()->id(), 'contenido' => json_encode(['motivo' => 'Control historico', 'notas' => 'Detalle privado']), 'version' => 1, 'finalizada_en' => $finalizada ? now() : null, 'created_at' => now(), 'updated_at' => now()]);
            $ids[] = $id;
        }

        return [...$ids, $medico, $otro];
    }

    public function test_registro_de_atencion_muestra_finalizadas_de_todas_las_fechas_sin_borradores(): void
    {
        [$anterior, $ayer] = $this->prepararRegistroDeAtencion();
        $this->mock(AccesoCompartido::class, fn ($mock) => $mock->shouldReceive('esAdministrador')->andReturnTrue());

        $respuesta = $this->getJson('/api/v1/citas/registro-atencion')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', (string) $ayer)->assertJsonPath('data.1.id', (string) $anterior)
            ->assertJsonPath('data.1.fecha', '2026-11-10')->assertJsonPath('data.1.motivoConsulta', 'Control historico')
            ->assertJsonPath('data.0.puedeVerDetalle', true)->assertJsonMissingPath('data.0.contenido');
        $this->assertSame(2, $respuesta->json('total'));
    }

    public function test_enfermeria_consulta_el_registro_operativo_sin_recibir_notas_clinicas(): void
    {
        [$cita] = $this->prepararRegistroDeAtencion();
        $this->mock(AccesoCompartido::class, function ($mock): void {
            $mock->shouldReceive('esAdministrador')->andReturnFalse();
            $mock->shouldReceive('permisos')->andReturn(['SIGNOS_VITALES_REGISTRAR']);
        });

        $this->getJson('/api/v1/citas/registro-atencion')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.puedeVerDetalle', false)->assertJsonMissingPath('data.0.notas')
            ->assertJsonMissingPath('data.0.contenido');
        $this->getJson('/api/v1/citas/'.$cita.'/atencion')->assertForbidden();
    }

    public function test_medico_solo_recibe_sus_atenciones_aunque_solicite_otro_profesional(): void
    {
        [$cita, $ajena, $borrador, $medico, $otro] = $this->prepararRegistroDeAtencion();
        $usuario = DB::connection('usuarios')->table('profesionales')->where('id', $medico)->value('usuario_id');
        $this->actingAs(new GenericUser(['id' => $usuario]));
        $this->mock(AccesoCompartido::class, function ($mock): void {
            $mock->shouldReceive('esAdministrador')->andReturnFalse();
            $mock->shouldReceive('permisos')->andReturn(['CONSULTORIO_VER']);
        });

        $this->getJson('/api/v1/citas/registro-atencion?medico='.$otro)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $cita)->assertJsonPath('data.0.puedeVerDetalle', true);
        $this->getJson('/api/v1/citas/'.$ajena.'/atencion')->assertForbidden();
    }

    public function test_registro_rechaza_usuarios_sin_permiso_de_atencion(): void
    {
        $this->prepararRegistroDeAtencion();
        $this->mock(AccesoCompartido::class, function ($mock): void {
            $mock->shouldReceive('esAdministrador')->andReturnFalse();
            $mock->shouldReceive('permisos')->andReturn([]);
        });

        $this->getJson('/api/v1/citas/registro-atencion')->assertForbidden();
    }

    public function test_guarda_atencion_de_la_cita_y_protege_contra_cambios_concurrentes(): void
    {
        $this->travelTo(Carbon::parse('2026-10-30 07:00', 'America/La_Paz'));
        $this->prepararAgendaDePrueba();
        $this->prepararAgendaDePrueba('Médico', '');
        $this->withoutMiddleware(VerificarSesionCompartida::class);
        $this->actingAs(new GenericUser(['id' => '00000000-0000-4000-8000-000000000001']));
        $this->mock(AccesoCompartido::class, fn ($mock) => $mock->shouldReceive('esAdministrador')->andReturnTrue());
        $paciente = $this->postJson('/api/v1/pacientes', ['nombres' => 'Prueba', 'apellido_paterno' => 'Cita', 'apellido_materno' => 'Clinica', 'ci' => 'ATEST-123', 'fecha_nacimiento' => '1990-01-01', 'genero' => 'Femenino', 'pais' => 'Bolivia', 'departamento' => 'Cochabamba', 'como_se_entero' => 'Otro'])->assertCreated()->json('data.id');
        $cita = $this->postJson('/api/citas', ['paciente_id' => $paciente, 'doctor' => 'Profesional prueba', 'especialidad' => 'General', 'consultorio' => '1', 'fecha' => '2026-11-13', 'hora' => '10:00', 'estado' => 'confirmada'])->assertCreated()->json('id');
        $url = '/api/v1/citas/'.$cita.'/atencion';
        $this->getJson($url)->assertOk()->assertJsonPath('data', null);
        $contenido = ['motivo' => 'Control', 'enfermedadActual' => 'Evolución', 'examenFisico' => '', 'antecedentes' => '', 'notas' => '', 'diagnosticos' => [['diagnostico' => '1A00 · CÓLERA', 'planes' => ['Hidratación']]], 'revision' => ['general' => 'Observación'], 'ordenes' => ['Hemograma']];
        $contenido['antecedentesEstructurados'] = [
            'vivienda' => 'Propia', 'serviciosBasicos' => 'Acceso parcial', 'alimentacion' => 'Dieta especial', 'habitos' => 'Tabaco',
            'hipertension' => 'Sí', 'diabetes' => 'No', 'tuberculosis' => 'Desconocido', 'chagas' => 'No refiere',
            'cardiopatia' => 'No', 'asma' => 'Sí', 'epoc' => 'No', 'enfermedadRenal' => 'No',
            'otroPatologico' => 'Otro antecedente referido', 'quirurgicos' => 'Cirugía previa', 'alergicos' => '', 'familiares' => 'Desconocido',
        ];
        $contenido['diagnosticos'][] = ['diagnostico' => 'OTRO · Diagnóstico de prueba', 'planes' => ['Indicación de prueba']];
        $contenido['ordenes'] = ['Medicamento de prueba — Cada 8 horas durante 2 días', 'Radiografía de prueba'];
        $this->putJson($url, ['version' => null, 'finalizar' => false, 'contenido' => $contenido])->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.contenido.revision.general', 'Observación')->assertJsonPath('data.contenido.antecedentesEstructurados.alergicos', '');
        $almacenado = json_decode(DB::table('atenciones_consulta')->where('cita_id', $cita)->value('contenido'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($contenido['antecedentesEstructurados'], $almacenado['antecedentesEstructurados']);
        $this->assertSame($contenido['ordenes'], $almacenado['ordenes']);
        $this->putJson($url, ['version' => null, 'finalizar' => true, 'contenido' => $contenido])->assertStatus(409);
        $contenido['antecedentesEstructurados']['quirurgicos'] = 'Múltiples cirugías previas';
        $contenido['antecedentesEstructurados']['alergicos'] = 'Alergia a medicamentos';
        $this->putJson($url, ['version' => 1, 'finalizar' => true, 'contenido' => $contenido])->assertOk()->assertJsonPath('data.version', 2);
        $lectura = $this->getJson($url)->assertOk()->assertJsonPath('data.contenido.diagnosticos.0.planes.0', 'Hidratación')->assertJsonPath('data.contenido.diagnosticos.1.planes.0', 'Indicación de prueba');
        $this->assertSame($contenido['antecedentesEstructurados'], $lectura->json('data.contenido.antecedentesEstructurados'));
        $this->assertSame($contenido['ordenes'], $lectura->json('data.contenido.ordenes'));
        $this->putJson($url, ['version' => 2, 'finalizar' => false, 'contenido' => $contenido])->assertStatus(409);
        $this->getJson('/api/citas')->assertOk()->assertJsonPath('0.id', (string) $cita)->assertJsonPath('0.atencionFinalizadaEn', fn ($value) => $value !== null);
    }

    public function test_historial_muestra_solo_atenciones_finalizadas_anteriores_del_mismo_paciente(): void
    {
        $this->travelTo(Carbon::parse('2026-10-30 07:00', 'America/La_Paz'));
        $this->prepararAgendaDePrueba();
        $this->prepararAgendaDePrueba('Médico', '');
        $this->withoutMiddleware(VerificarSesionCompartida::class);
        $this->actingAs(new GenericUser(['id' => '00000000-0000-4000-8000-000000000001']));
        $this->mock(AccesoCompartido::class, fn ($mock) => $mock->shouldReceive('esAdministrador')->andReturnTrue());
        $datos = ['nombres' => 'Prueba', 'apellido_paterno' => 'Cita', 'apellido_materno' => 'Clinica', 'ci' => 'HIST-1', 'fecha_nacimiento' => '1990-01-01', 'genero' => 'Femenino', 'pais' => 'Bolivia', 'departamento' => 'Cochabamba', 'como_se_entero' => 'Otro'];
        $paciente = $this->postJson('/api/v1/pacientes', $datos)->assertCreated()->json('data.id');
        $otro = $this->postJson('/api/v1/pacientes', [...$datos, 'ci' => 'HIST-2'])->assertCreated()->json('data.id');
        $cita = ['paciente_id' => $paciente, 'doctor' => 'Médico', 'especialidad' => 'General', 'consultorio' => '1', 'fecha' => '2026-11-10', 'hora' => '10:00', 'estado' => 'confirmada'];
        $anterior = $this->postJson('/api/citas', $cita)->assertCreated()->json('id');
        $actual = $this->postJson('/api/citas', [...$cita, 'fecha' => '2026-11-13'])->assertCreated()->json('id');
        $ajeno = $this->postJson('/api/citas', [...$cita, 'paciente_id' => $otro, 'fecha' => '2026-11-09'])->assertCreated()->json('id');
        $futuro = $this->postJson('/api/citas', [...$cita, 'fecha' => '2026-11-14'])->assertCreated()->json('id');
        $borrador = $this->postJson('/api/citas', [...$cita, 'fecha' => '2026-11-11'])->assertCreated()->json('id');
        $contenido = ['motivo' => 'Control', 'enfermedadActual' => '', 'examenFisico' => '', 'antecedentes' => '', 'notas' => '', 'diagnosticos' => [], 'revision' => [], 'ordenes' => []];
        $contenido['antecedentesEstructurados'] = ['hipertension' => 'Sí', 'quirurgicos' => 'Cirugía previa', 'alergicos' => 'Alergia a medicamentos', 'familiares' => 'Diabetes'];
        $contenido['ordenes'] = ['Medicamento de prueba — Cada 8 horas durante 2 días'];
        foreach ([$anterior, $ajeno, $futuro] as $id) {
            $this->putJson('/api/v1/citas/'.$id.'/atencion', ['version' => null, 'finalizar' => true, 'contenido' => $contenido])->assertOk();
        }
        $this->putJson('/api/v1/citas/'.$borrador.'/atencion', ['version' => null, 'finalizar' => false, 'contenido' => $contenido])->assertOk();
        DB::table('valoraciones_signos_vitales')->insert(['cita_id' => $anterior, 'registrado_por' => '00000000-0000-4000-8000-000000000001', 'mediciones' => json_encode([['nombre' => 'Temperatura', 'valor' => '37', 'unidad' => '°C']]), 'created_at' => now()]);
        $historial = $this->getJson('/api/v1/citas/'.$actual.'/historial')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.citaId', (string) $anterior)->assertJsonPath('data.0.contenido.motivo', 'Control')->assertJsonPath('data.0.signosVitales.0.valor', '37');
        $this->assertSame($contenido['antecedentesEstructurados'], $historial->json('data.0.contenido.antecedentesEstructurados'));
        $this->assertSame($contenido['ordenes'], $historial->json('data.0.contenido.ordenes'));
    }

    public function test_historial_no_se_expone_a_usuarios_sin_permiso(): void
    {
        $this->travelTo(Carbon::parse('2026-10-30 07:00', 'America/La_Paz'));
        $this->prepararAgendaDePrueba();
        $this->prepararAgendaDePrueba('Médico', '');
        $this->withoutMiddleware(VerificarSesionCompartida::class);
        $this->actingAs(new GenericUser(['id' => '00000000-0000-4000-8000-000000000001']));
        $paciente = $this->postJson('/api/v1/pacientes', ['nombres' => 'Prueba', 'apellido_paterno' => 'Cita', 'apellido_materno' => 'Clinica', 'ci' => 'HIST-3', 'fecha_nacimiento' => '1990-01-01', 'genero' => 'Femenino', 'pais' => 'Bolivia', 'departamento' => 'Cochabamba', 'como_se_entero' => 'Otro'])->assertCreated()->json('data.id');
        $cita = $this->postJson('/api/citas', ['paciente_id' => $paciente, 'doctor' => 'Médico', 'especialidad' => 'General', 'consultorio' => '1', 'fecha' => '2026-11-13', 'hora' => '10:00', 'estado' => 'confirmada'])->assertCreated()->json('id');
        $this->mock(AccesoCompartido::class, function ($mock): void {
            $mock->shouldReceive('esAdministrador')->andReturnFalse();
            $mock->shouldReceive('permisos')->andReturn([]);
        });
        $this->getJson('/api/v1/citas/'.$cita.'/historial')->assertForbidden();
    }

    public function test_conserva_documentos_y_antecedentes_al_guardar_otras_secciones(): void
    {
        $this->travelTo(Carbon::parse('2026-10-30 07:00', 'America/La_Paz'));
        $this->prepararAgendaDePrueba();
        $this->prepararAgendaDePrueba('Médico', '');
        $this->withoutMiddleware(VerificarSesionCompartida::class);
        $this->actingAs(new GenericUser(['id' => '00000000-0000-4000-8000-000000000001']));
        $this->mock(AccesoCompartido::class, fn ($mock) => $mock->shouldReceive('esAdministrador')->andReturnTrue());
        $paciente = $this->postJson('/api/v1/pacientes', ['nombres' => 'Prueba', 'apellido_paterno' => 'Consulta', 'apellido_materno' => 'Persistente', 'ci' => 'DOC-CONSULTA-1', 'fecha_nacimiento' => '1990-01-01', 'genero' => 'Femenino', 'pais' => 'Bolivia', 'departamento' => 'Cochabamba', 'como_se_entero' => 'Otro'])->assertCreated()->json('data.id');
        $cita = $this->postJson('/api/citas', ['paciente_id' => $paciente, 'doctor' => 'Profesional prueba', 'especialidad' => 'General', 'consultorio' => '1', 'fecha' => '2026-11-23', 'hora' => '10:00', 'estado' => 'confirmada'])->assertCreated()->json('id');
        $url = '/api/v1/citas/'.$cita.'/atencion';
        $contenido = ['motivo' => 'Control', 'enfermedadActual' => '', 'examenFisico' => '', 'antecedentes' => '', 'notas' => '', 'diagnosticos' => [], 'revision' => ['general' => '{"estados":["Estable"],"detalle":"Evaluación registrada"}'], 'ordenes' => []];
        $recetas = [['tipo' => 'Receta médica', 'detalle' => 'Indicaciones de prueba', 'receta' => ['id' => 'receta-1', 'medicamentos' => [['nombre' => 'Medicamento de prueba', 'dosis' => 'Dosis de prueba']], 'indicaciones' => 'Control']]];
        $ordenes = [['tipo' => 'Internación', 'detalle' => 'Observación', 'datos' => ['servicio' => 'Medicina interna', 'diagnostico' => 'Observación']]];
        $antecedentes = ['alergicos' => 'Alergia a medicamentos'];
        $this->putJson($url, ['version' => null, 'finalizar' => false, 'contenido' => [...$contenido, 'antecedentesEstructurados' => $antecedentes, 'documentos' => ['recetas' => $recetas, 'ordenes' => $ordenes]]])->assertOk();

        $this->putJson($url, ['version' => 1, 'finalizar' => false, 'contenido' => [...$contenido, 'notas' => 'Nueva evolución']])->assertOk()->assertJsonPath('data.version', 2);

        $guardado = json_decode(DB::table('atenciones_consulta')->where('cita_id', $cita)->value('contenido'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($recetas, $guardado['documentos']['recetas']);
        $this->assertDatabaseHas('prescripciones_consulta', [
            'cita_id' => $cita,
            'tipo' => 'Medicamento',
            'nombre' => 'Medicamento de prueba',
            'cantidad' => 1,
        ]);
        $this->assertSame($ordenes, $guardado['documentos']['ordenes']);
        $this->assertSame($antecedentes, $guardado['antecedentesEstructurados']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.contenido.notas', 'Nueva evolución')->assertJsonPath('data.contenido.revision.general', $contenido['revision']['general']);

        $laboratorio = [['tipo' => 'Laboratorio', 'detalle' => 'Hemograma', 'estudios' => [['id' => 'lab-1', 'nombre' => 'Hemograma']]]];
        $this->putJson($url, ['version' => 2, 'finalizar' => false, 'contenido' => [...$contenido, 'documentos' => ['ordenes' => $laboratorio]]])->assertOk();
        $lectura = $this->getJson($url)->assertOk();
        $this->assertSame($recetas, $lectura->json('data.contenido.documentos.recetas'));
        $this->assertSame($laboratorio, $lectura->json('data.contenido.documentos.ordenes'));
    }
}
