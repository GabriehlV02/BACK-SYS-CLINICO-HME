<?php

namespace Tests\Feature;

use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentosConsultaTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->prepararReferenciasContablesDePrueba();
    }

    public function test_archiva_el_pdf_de_la_cita_y_lo_recupera_desde_la_historia_del_paciente(): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-10-30 07:00', 'America/La_Paz'));
        $this->prepararAgendaDePrueba();
        $this->prepararAgendaDePrueba('Médico', '');
        $this->withoutMiddleware(VerificarSesionCompartida::class);
        $this->actingAs(new GenericUser(['id' => '00000000-0000-4000-8000-000000000001']));
        $paciente = $this->postJson('/api/v1/pacientes', ['nombres' => 'Prueba', 'apellido_paterno' => 'Documento', 'apellido_materno' => 'Consulta', 'ci' => 'PDF-CONSULTA-1', 'fecha_nacimiento' => '1990-01-01', 'genero' => 'Femenino', 'pais' => 'Bolivia', 'departamento' => 'Cochabamba', 'como_se_entero' => 'Otro'])->assertCreated()->json('data.id');
        $cita = $this->postJson('/api/citas', ['paciente_id' => $paciente, 'doctor' => 'Profesional prueba', 'especialidad' => 'General', 'consultorio' => '1', 'fecha' => '2026-11-23', 'hora' => '11:00', 'estado' => 'confirmada'])->assertCreated()->json('id');
        $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF";

        $documento = $this->postJson('/api/v1/citas/'.$cita.'/documento-clinico', [
            'archivo' => UploadedFile::fake()->createWithContent('consulta.pdf', $pdf),
            'tipo' => 'hoja_consulta_ambulatoria', 'titulo' => 'Atención ambulatoria',
        ])->assertCreated()->assertJsonPath('data.paciente_id', $paciente)->json('data.id');

        $this->assertDatabaseHas('documentos_historia_clinica', ['id' => $documento, 'paciente_id' => $paciente, 'referencia_id' => (string) $cita, 'tipo' => 'hoja_consulta_ambulatoria', 'creado_por' => '00000000-0000-4000-8000-000000000001']);
        $ruta = DB::table('documentos_historia_clinica')->where('id', $documento)->value('ruta');
        Storage::disk('local')->assertExists($ruta);
        $this->getJson('/api/v1/pacientes/'.$paciente.'/documentos-clinicos')->assertOk()->assertJsonPath('data.0.id', $documento);
        $this->get('/api/v1/documentos-clinicos/'.$documento.'/archivo')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }
}
