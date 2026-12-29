<?php

namespace Tests\Feature;

use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BuscadorEstudiosOrthancTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->prepararReferenciasContablesDePrueba();
    }

    private function estudio(int $numero): array
    {
        return ['ID' => sprintf('%08x', $numero).'-aaaaaaaa-bbbbbbbb-cccccccc-dddddddd', 'MainDicomTags' => ['StudyDescription' => 'Radiografia '.$numero, 'StudyDate' => '20261130', 'StudyInstanceUID' => '1.2.3.'.$numero], 'PatientMainDicomTags' => ['PatientID' => 'QA-'.$numero, 'PatientName' => 'Paciente^Prueba'], 'Series' => ['serie-1']];
    }

    public function test_requiere_sesion_para_buscar(): void
    {
        $this->getJson('/api/orthanc/estudios/buscar')->assertUnauthorized();
    }

    public function test_carga_solo_los_cinco_ultimos_recibidos_sin_listar_todos_ni_leer_series(): void
    {
        $this->withoutMiddleware(VerificarSesionCompartida::class);
        config(['orthanc.url' => 'http://orthanc.test']);
        Http::preventStrayRequests();
        $cambios = array_map(fn ($i) => ['ID' => $this->estudio($i)['ID'], 'ChangeType' => 'NewStudy', 'Seq' => 1000 + $i], range(1, 8));
        Http::fake(function ($request) use ($cambios) {
            if (str_contains($request->url(), '/changes?last=')) {
                return Http::response(['Last' => 1008]);
            }
            if (str_contains($request->url(), '/changes?since=')) {
                return Http::response(['Changes' => $cambios]);
            }
            foreach (range(1, 8) as $i) {
                if ($request->url() === 'http://orthanc.test/studies/'.$this->estudio($i)['ID']) {
                    return Http::response($this->estudio($i));
                }
            }
            throw new \RuntimeException('Consulta no limitada: '.$request->url());
        });
        $this->getJson('/api/orthanc/estudios/buscar')->assertOk()->assertJsonCount(5, 'data')->assertJsonPath('data.0.id', $this->estudio(8)['ID'])->assertJsonPath('data.4.id', $this->estudio(4)['ID']);
        Http::assertSentCount(7);
    }

    public function test_busqueda_se_realiza_en_orthanc_con_limite_cinco(): void
    {
        $this->withoutMiddleware(VerificarSesionCompartida::class);
        config(['orthanc.url' => 'http://orthanc.test']);
        Http::preventStrayRequests();
        Http::fake(['orthanc.test/tools/find' => Http::response(array_map(fn ($i) => $this->estudio($i), range(1, 5)))]);
        $this->getJson('/api/orthanc/estudios/buscar?q=Paciente')->assertOk()->assertJsonCount(5, 'data');
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['Level'] === 'Study' && $request['Limit'] === 5 && $request['Query']['PatientName'] === '*Paciente*');
        Http::assertSentCount(1);
    }

    public function test_busca_en_documento_descripcion_y_acceso_sin_duplicar_resultados(): void
    {
        $this->withoutMiddleware(VerificarSesionCompartida::class);
        config(['orthanc.url' => 'http://orthanc.test']);
        Http::preventStrayRequests();
        Http::fake(['orthanc.test/tools/find' => Http::response([$this->estudio(1)])]);
        $this->getJson('/api/orthanc/estudios/buscar?q=QA')->assertOk()->assertJsonCount(1, 'data');
        Http::assertSentCount(4);
        Http::assertSent(fn ($request) => isset($request['Query']['PatientID']));
        Http::assertSent(fn ($request) => isset($request['Query']['StudyDescription']));
    }

    public function test_uid_se_busca_exacto_y_terminos_cortos_no_consultan_el_servidor(): void
    {
        $this->withoutMiddleware(VerificarSesionCompartida::class);
        config(['orthanc.url' => 'http://orthanc.test']);
        Http::preventStrayRequests();
        Http::fake(['orthanc.test/tools/find' => Http::response([$this->estudio(1)])]);
        $this->getJson('/api/orthanc/estudios/buscar?q=a')->assertOk()->assertJsonCount(0, 'data');
        Http::assertNothingSent();
        $this->getJson('/api/orthanc/estudios/buscar?q=1.2.3.1')->assertOk()->assertJsonCount(1, 'data');
        Http::assertSent(fn ($request) => $request['Query']['StudyInstanceUID'] === '1.2.3.1');
    }

    public function test_sin_conexion_no_devuelve_resultados_parciales(): void
    {
        $this->withoutMiddleware(VerificarSesionCompartida::class);
        config(['orthanc.url' => 'http://orthanc.test']);
        Http::preventStrayRequests();
        Http::fake(['orthanc.test/changes*' => Http::response([], 503)]);
        $this->getJson('/api/orthanc/estudios/buscar')->assertServerError();
    }

    public function test_prioriza_el_documento_exacto_antes_de_coincidencias_parciales(): void
    {
        $this->withoutMiddleware(VerificarSesionCompartida::class);
        config(['orthanc.url' => 'http://orthanc.test']);
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            if (($request['Query']['PatientID'] ?? null) === '1234') {
                return Http::response([$this->estudio(9)]);
            }

            return Http::response(array_map(fn ($i) => $this->estudio($i), range(1, 5)));
        });
        $this->getJson('/api/orthanc/estudios/buscar?q=1234')->assertOk()->assertJsonCount(5, 'data')->assertJsonPath('data.0.id', $this->estudio(9)['ID']);
        Http::assertSentCount(2);
    }
}
