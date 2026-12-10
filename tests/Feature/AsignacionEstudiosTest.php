<?php

namespace Tests\Feature;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AsignacionEstudiosTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->prepararReferenciasContablesDePrueba();
    }

    private function preparar(): array
    {
        $this->withoutMiddleware(VerificarSesionCompartida::class);
        Storage::fake('local');
        $medico = $this->prepararAgendaDePrueba('Ana', 'Medica');
        $otro = $this->prepararAgendaDePrueba('Otro', 'Medico');
        Schema::connection('usuarios')->table('usuarios_sistema', function (Blueprint $table): void {
            $table->string('estado');
            $table->string('tipo_usuario');
        });
        foreach ([$medico, $otro] as $id) {
            DB::connection('usuarios')->table('usuarios_sistema')->insert(['id' => DB::connection('usuarios')->table('profesionales')->where('id', $id)->value('usuario_id'), 'estado' => 'ACTIVO', 'tipo_usuario' => 'EMPRESA']);
        }
        $this->mock(AccesoCompartido::class, function ($mock): void {
            $mock->shouldReceive('esAdministrador')->andReturnFalse();
            $mock->shouldReceive('exigir')->withArgs(fn ($id, $permiso) => $permiso === 'ESTUDIOS_PUBLICAR')->andReturnNull();
        });
        $this->actingAs(new GenericUser(['id' => (string) Str::uuid(), 'nombres' => 'Tecnico', 'apellidos' => 'Prueba']));
        $paciente = $this->postJson('/api/v1/pacientes', ['nombres' => 'Paciente', 'apellido_paterno' => 'Estudios', 'apellido_materno' => 'Prueba', 'ci' => 'ASIGNACION-QA', 'fecha_nacimiento' => '1990-01-01', 'genero' => 'Femenino', 'pais' => 'Bolivia', 'departamento' => 'Cochabamba', 'como_se_entero' => 'Otro'])->assertCreated()->json('data.id');
        $estudio = $this->postJson("/api/v1/pacientes/{$paciente}/estudios", ['tipo' => 'RADIOGRAFIA', 'nombre' => 'Radiografia AP'])->assertCreated()->json('data.id');

        return [$estudio, $medico, $otro];
    }

    private function cargar(string $estudio, string $medico): TestResponse
    {
        return $this->postJson("/api/v1/estudios/{$estudio}/archivo", ['archivo' => UploadedFile::fake()->create('toma.png', 10, 'image/png'), 'medico_informante_id' => $medico]);
    }

    private function iniciarMedico(string $medico): void
    {
        $usuario = DB::connection('usuarios')->table('profesionales')->where('id', $medico)->value('usuario_id');
        $this->actingAs(new GenericUser(['id' => $usuario, 'nombres' => 'Ana', 'apellidos' => 'Medica']));
    }

    public function test_recordatorio_llega_solo_al_medico_asignado_y_desaparece_cuando_se_informa(): void
    {
        $this->freezeTime();
        [$estudio, $medico, $otro] = $this->preparar();
        $this->cargar($estudio, $medico)->assertOk();
        $this->getJson('/api/v1/estudios/pendientes-informe')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.medico_informante_id', $medico);
        $this->getJson('/api/v1/estudios/pendientes-informe?buscar=Radiografia')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/estudios/pendientes-informe?buscar=INEXISTENTE')->assertOk()->assertJsonCount(0, 'data');
        $url = "/api/v1/estudios/$estudio/recordatorio";
        $this->postJson($url)->assertOk();
        $this->postJson($url)->assertStatus(429);
        $this->assertDatabaseCount('recordatorios_informes', 1);
        $this->assertDatabaseHas('recordatorios_informes', ['estudio_id' => $estudio, 'medico_id' => $medico, 'envios' => 1]);
        $this->travel(16)->minutes();
        $this->postJson($url)->assertOk();
        $this->assertDatabaseHas('recordatorios_informes', ['estudio_id' => $estudio, 'envios' => 2]);
        $this->iniciarMedico($otro);
        $this->getJson('/api/v1/estudios/recordatorios')->assertOk()->assertJsonCount(0, 'data');
        $this->iniciarMedico($medico);
        $this->getJson('/api/v1/estudios/recordatorios')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $estudio);
        DB::table('estudios')->where('id', $estudio)->update(['estado' => 'INFORMADO', 'informe' => 'Informe QA']);
        $this->getJson('/api/v1/estudios/recordatorios')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/estudios/pendientes-informe')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson($url)->assertUnprocessable();
    }

    public function test_no_permite_recordatorios_sin_permiso_ni_sin_estudio_cargado(): void
    {
        [$estudio, $medico] = $this->preparar();
        $url = "/api/v1/estudios/$estudio/recordatorio";
        $this->postJson($url)->assertUnprocessable();
        $this->cargar($estudio, $medico)->assertOk();
        $this->mock(AccesoCompartido::class, function ($mock): void {
            $mock->shouldReceive('esAdministrador')->andReturnFalse();
            $mock->shouldReceive('exigir')->andThrow(new HttpException(403));
        });
        $this->getJson('/api/v1/estudios/pendientes-informe')->assertForbidden();
        $this->postJson($url)->assertForbidden();
        $this->assertDatabaseCount('recordatorios_informes', 0);
    }

    public function test_requiere_sesion_para_cargar_y_consultar_asignaciones(): void
    {
        $this->getJson('/api/v1/estudios/pendientes-informe')->assertUnauthorized();
        $this->getJson('/api/v1/estudios/recordatorios')->assertUnauthorized();
        $this->postJson('/api/v1/estudios/'.Str::uuid().'/recordatorio')->assertUnauthorized();
        $this->getJson('/api/v1/estudios/biblioteca')->assertUnauthorized();
        $this->getJson('/api/v1/estudios/interpretaciones')->assertUnauthorized();
        $this->postJson('/api/v1/estudios/'.Str::uuid().'/archivo', [])->assertUnauthorized();
    }

    public function test_biblioteca_conserva_el_estudio_cargado_y_la_agenda_solo_muestra_pendientes(): void
    {
        [$estudio, $medico] = $this->preparar();
        $this->getJson('/api/v1/estudios/agenda')->assertOk()->assertJsonPath('data.0.id', $estudio);
        $this->cargar($estudio, $medico)->assertOk();

        $this->getJson('/api/v1/estudios/agenda')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/estudios/biblioteca')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $estudio)
            ->assertJsonPath('data.0.estado', 'REALIZADO')->assertJsonMissingPath('data.0.informe');

        DB::table('estudios')->where('id', $estudio)->update(['estado' => 'INFORMADO']);
        $this->getJson('/api/v1/estudios/biblioteca')->assertOk()->assertJsonPath('data.0.estado', 'INFORMADO');
        $this->assertDatabaseHas('estudios', ['id' => $estudio, 'estado' => 'INFORMADO']);
    }

    public function test_guarda_archivo_y_asignacion_juntos(): void
    {
        [$estudio, $medico] = $this->preparar();
        $autor = auth()->id();
        $respuesta = $this->cargar($estudio, $medico)->assertOk()->assertJsonPath('data.estado', 'REALIZADO')->assertJsonPath('data.medico_informante_id', $medico);
        $this->assertDatabaseHas('estudios', ['id' => $estudio, 'medico_informante_nombre' => 'Ana Medica', 'asignado_por' => $autor]);
        Storage::disk('local')->assertExists($respuesta->json('data.archivos.0.ruta'));
    }

    public function test_permite_asignar_y_abrir_un_zip_que_supera_el_limite_anterior(): void
    {
        [$estudio, $medico] = $this->preparar();
        $url = "/api/v1/estudios/{$estudio}/archivo";
        $archivo = UploadedFile::fake()->create('tomografia.zip', 70 * 1024, 'application/zip');
        $this->postJson($url, ['archivo' => $archivo, 'medico_informante_id' => $medico])
            ->assertOk()->assertJsonPath('data.archivos.0.nombre', 'tomografia.zip');
        $this->iniciarMedico($medico);
        $this->getJson($url)->assertOk()->assertHeader('Content-Disposition', 'inline; filename=tomografia.zip');
    }

    public function test_exige_archivo_y_medico_con_cuenta_activa(): void
    {
        [$estudio, $medico] = $this->preparar();
        $this->postJson("/api/v1/estudios/{$estudio}/archivo", [])->assertUnprocessable()->assertJsonValidationErrors(['archivo', 'medico_informante_id']);
        DB::connection('usuarios')->table('usuarios_sistema')->update(['estado' => 'INACTIVO']);
        $this->cargar($estudio, $medico)->assertUnprocessable()->assertJsonValidationErrors('medico_informante_id');
        $this->assertDatabaseHas('estudios', ['id' => $estudio, 'estado' => 'SOLICITADO', 'medico_informante_id' => null]);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_otro_medico_no_recibe_el_estudio_ni_puede_abrirlo_o_informarlo(): void
    {
        [$estudio, $medico, $otro] = $this->preparar();
        $this->cargar($estudio, $medico)->assertOk();
        $this->iniciarMedico($otro);
        $this->getJson('/api/v1/estudios/interpretaciones')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/estudios/{$estudio}/archivo")->assertForbidden();
        $this->postJson("/api/v1/estudios/{$estudio}/informe", ['archivo' => UploadedFile::fake()->create('informe.pdf', 10, 'application/pdf')])->assertForbidden();
        $this->assertDatabaseHas('estudios', ['id' => $estudio, 'estado' => 'REALIZADO', 'informe' => null]);
    }

    public function test_medico_asignado_abre_estudio_y_sube_informe_con_autoria_del_usuario(): void
    {
        [$estudio, $medico] = $this->preparar();
        $this->cargar($estudio, $medico)->assertOk();
        $this->iniciarMedico($medico);
        $this->getJson('/api/v1/estudios/interpretaciones')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $estudio);
        $this->getJson("/api/v1/estudios/{$estudio}/archivo")->assertOk();
        $this->postJson("/api/v1/estudios/{$estudio}/informe", ['archivo' => UploadedFile::fake()->create('informe.pdf', 10, 'application/pdf'), 'informado_por' => 'Falsificado'])->assertOk()->assertJsonPath('data.estado', 'INFORMADO')->assertJsonPath('data.informado_por', 'Ana Medica');
        $this->getJson('/api/v1/estudios/interpretaciones')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/estudios/interpretaciones/realizadas')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/estudios/{$estudio}/informe")->assertOk();
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    public function test_carga_rechazada_no_deja_archivos_huerfanos_ni_reabre_estudio_cancelado(): void
    {
        [$estudio, $medico] = $this->preparar();
        DB::table('estudios')->where('id', $estudio)->update(['estado' => 'CANCELADO']);
        $this->cargar($estudio, $medico)->assertUnprocessable();
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertDatabaseHas('estudios', ['id' => $estudio, 'estado' => 'CANCELADO', 'medico_informante_id' => null]);
    }

    public function test_carga_exige_permiso_operativo(): void
    {
        [$estudio, $medico] = $this->preparar();
        $this->mock(AccesoCompartido::class, function ($mock): void {
            $mock->shouldReceive('esAdministrador')->andReturnFalse();
            $mock->shouldReceive('exigir')->with(auth()->id(), 'ESTUDIOS_PUBLICAR')->once()->andThrow(new HttpException(403));
        });
        $this->cargar($estudio, $medico)->assertForbidden();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_administrador_conserva_la_supervision_de_estudios_anteriores_sin_asignacion(): void
    {
        [$estudio, $medico] = $this->preparar();
        $this->cargar($estudio, $medico)->assertOk();
        DB::table('estudios')->where('id', $estudio)->update(['medico_informante_id' => null, 'medico_informante_nombre' => null]);
        $this->mock(AccesoCompartido::class, function ($mock): void {
            $mock->shouldReceive('esAdministrador')->andReturnTrue();
        });
        $this->getJson('/api/v1/estudios/interpretaciones')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $estudio);
        $this->getJson("/api/v1/estudios/{$estudio}/archivo")->assertOk();
    }

    public function test_vincula_estudio_orthanc_y_el_medico_asignado_puede_abrirlo(): void
    {
        [$estudio, $medico] = $this->preparar();
        $orthanc = '12345678-aaaaaaaa-bbbbbbbb-cccccccc-dddddddd';
        config(['orthanc.url' => 'http://orthanc.test']);
        Http::preventStrayRequests();
        Http::fake([
            'orthanc.test/studies/'.$orthanc => Http::response(['ID' => $orthanc, 'MainDicomTags' => ['StudyDescription' => 'Radiografia AP', 'StudyInstanceUID' => '1.2.3'], 'PatientMainDicomTags' => ['PatientID' => 'ASIGNACION-QA'], 'Series' => []]),
            'orthanc.test/studies/'.$orthanc.'/archive' => Http::response('archivo-dicom-qa', 200, ['Content-Type' => 'application/zip']),
        ]);
        $this->postJson("/api/v1/estudios/{$estudio}/archivo", ['orthanc_id' => $orthanc, 'medico_informante_id' => $medico])->assertOk()->assertJsonPath('data.archivos.0.orthanc_id', $orthanc)->assertJsonPath('data.estado', 'REALIZADO');
        Http::assertSentCount(1);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->iniciarMedico($medico);
        $this->getJson("/api/v1/estudios/{$estudio}/archivo")->assertOk()->assertContent('archivo-dicom-qa');
        $this->getJson('/api/v1/estudios/interpretaciones')->assertOk()->assertJsonPath('data.0.id', $estudio);
    }

    public function test_no_permite_ruta_arbitraria_o_dos_origenes_al_vincular(): void
    {
        [$estudio, $medico] = $this->preparar();
        Http::preventStrayRequests();
        Http::fake();
        $this->postJson("/api/v1/estudios/{$estudio}/archivo", ['orthanc_id' => '../system', 'medico_informante_id' => $medico])->assertUnprocessable()->assertJsonValidationErrors('orthanc_id');
        $this->postJson("/api/v1/estudios/{$estudio}/archivo", ['orthanc_id' => '12345678-aaaaaaaa-bbbbbbbb-cccccccc-dddddddd', 'archivo' => UploadedFile::fake()->create('toma.png', 10, 'image/png'), 'medico_informante_id' => $medico])->assertUnprocessable();
        Http::assertNothingSent();
        $this->assertDatabaseHas('estudios', ['id' => $estudio, 'estado' => 'SOLICITADO']);
    }

    public function test_no_asigna_un_estudio_que_ya_se_elimino_de_orthanc(): void
    {
        [$estudio, $medico] = $this->preparar();
        config(['orthanc.url' => 'http://orthanc.test']);
        Http::preventStrayRequests();
        Http::fake(['orthanc.test/studies/*' => Http::response([], 404)]);
        $this->postJson("/api/v1/estudios/{$estudio}/archivo", ['orthanc_id' => '12345678-aaaaaaaa-bbbbbbbb-cccccccc-dddddddd', 'medico_informante_id' => $medico])->assertUnprocessable()->assertJsonValidationErrors('orthanc_id');
        $this->assertDatabaseHas('estudios', ['id' => $estudio, 'estado' => 'SOLICITADO', 'medico_informante_id' => null]);
    }
}
