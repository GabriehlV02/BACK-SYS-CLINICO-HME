<?php

namespace Tests\Feature;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Http\Middleware\RegistrarAuditoriaAccion;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CorreccionesEmergenciasTest extends TestCase
{
    use RefreshDatabase;

    private array $permisos = ['CONSULTAS_ATENDER', 'SIGNOS_VITALES_REGISTRAR'];

    protected function beforeRefreshingDatabase(): void
    {
        $this->prepararReferenciasContablesDePrueba();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(RegistrarAuditoriaAccion::class);
        Schema::create('roles_qa', function (Blueprint $table): void {
            $table->string('codigo');
            $table->string('nombre');
        });
        $usuario = new GenericUser(['id' => '11111111-1111-4111-8111-111111111111', 'nombres' => 'QA', 'apellidos' => 'Emergencias']);
        $this->mock(AccesoCompartido::class, function ($mock) use ($usuario): void {
            $mock->shouldReceive('verificar')->andReturn($usuario);
            $mock->shouldReceive('esAdministrador')->with($usuario->id)->andReturnFalse();
            $mock->shouldReceive('permisos')->with($usuario->id)->andReturnUsing(fn (): array => $this->permisos);
            $mock->shouldReceive('roles')->andReturnUsing(fn () => DB::table('roles_qa as r'));
            $mock->shouldReceive('exigir')->andReturnUsing(function (string $id, string $permiso): void {
                abort_unless(in_array($permiso, $this->permisos, true), 403);
            });
        });
        $this->withHeader('Authorization', 'Bearer token-qa');
    }

    private function abrir(string $cubiculo = '1', string $ci = 'QA-123'): array
    {
        return $this->postJson('/api/emergencias', ['cubiculo' => $cubiculo, 'identidad' => ['documento' => $ci, 'nombres' => 'PACIENTE', 'apellidos' => 'QA']])->assertCreated()->json();
    }

    private function cargo(string $id, bool $porHora = false): void
    {
        $row = DB::table('emergencias')->where('id', $id)->first();
        $datos = json_decode($row->datos_ingreso, true);
        $datos['consumos'][] = ['registroId' => (string) Str::uuid(), 'itemId' => 'QA', 'nombre' => 'EQUIPO QA', 'cantidad' => 1, 'precio' => $porHora ? 40 : 100,
            'porHora' => $porHora, 'cobroHorasEnteras' => true, 'inicio' => now()->subHours(2)->toIso8601String(), 'fin' => now()->toIso8601String(), 'tiempoAcumuladoMs' => 7200000];
        DB::table('emergencias')->where('id', $id)->update(['datos_ingreso' => json_encode($datos)]);
    }

    private function cierre(): array
    {
        return ['condicionEgreso' => 'vivo', 'causaEgreso' => 'hospitalaria'];
    }

    public function test_una_sesion_sin_permisos_no_puede_abrir_cerrar_cobrar_ni_trasladar(): void
    {
        $id = $this->abrir()['id'];
        $this->permisos = [];
        $this->postJson('/api/emergencias', ['cubiculo' => '2'])->assertForbidden();
        $this->postJson("/api/emergencias/$id/cierre", $this->cierre())->assertForbidden();
        $this->postJson("/api/emergencias/$id/pagos", [])->assertForbidden();
        $this->postJson("/api/emergencias/$id/traslado-internacion", [])->assertForbidden();
        $this->getJson('/api/internaciones-compartidas')->assertForbidden();
        $this->assertDatabaseHas('atenciones', ['estado' => 'en_curso']);
        $this->assertDatabaseCount('emergencias', 1);
    }

    public function test_recepcion_persiste_preinternacion_y_enfermeria_puede_confirmarla(): void
    {
        $this->aislarUsuarios();
        Schema::connection('usuarios')->create('profesionales', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('nombres');
            $table->string('apellidos');
            $table->boolean('activo');
        });
        $profesional = (string) Str::uuid();
        DB::connection('usuarios')->table('profesionales')->insert([
            'id' => $profesional, 'nombres' => 'MEDICO', 'apellidos' => 'QA', 'activo' => true,
        ]);
        $paciente = (string) Str::uuid();
        DB::table('pacientes')->insert([
            'id' => $paciente, 'nombres' => 'PACIENTE', 'apellido_paterno' => 'QA',
            'apellido_materno' => '', 'ci' => 'QA-123', 'fecha_nacimiento' => '1990-01-01', 'genero' => 'femenino',
        ]);
        $url = '/api/v1/recepcion/preinternaciones';
        $datos = [
            'pacienteId' => $paciente, 'profesionalId' => $profesional,
            'motivo' => 'Ingreso QA', 'fechaIngreso' => '2026-12-10', 'horaIngreso' => '11:00',
            'origen' => 'Consulta externa', 'servicio' => 'Medicina interna',
            'datosPaciente' => ['direccion' => 'DIRECCION QA', 'telefono' => '70000000', 'responsableNombre' => 'RESPONSABLE QA'],
        ];

        $this->postJson($url, $datos)->assertForbidden();
        $this->permisos = ['RECEPCION_CAJA_VER'];
        $id = $this->postJson($url, $datos)->assertCreated()
            ->assertJsonPath('data.estado', 'preinternacion')
            ->assertJsonPath('data.medico', 'MEDICO QA')->json('data.id');
        $this->assertDatabaseHas('internaciones_compartidas', [
            'id' => $id, 'paciente_id' => $paciente, 'emergencia_id' => null, 'ci_activo' => 'QA123',
        ]);
        $this->postJson($url, $datos)->assertConflict();

        $this->permisos = ['INTERNACION_GESTIONAR'];
        $this->getJson('/api/internaciones-compartidas')->assertOk()
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.datosPaciente.responsableNombre', 'RESPONSABLE QA');
        $this->patchJson('/api/internaciones-compartidas/'.$id, [
            'revision' => 1, 'estado' => 'confirmada', 'sala' => '105', 'cama' => 'A',
        ])->assertOk()->assertJsonPath('data.estado', 'confirmada');
        $this->assertDatabaseHas('internaciones_compartidas', ['id' => $id, 'cama_activa' => '105|A', 'revision' => 2]);
    }

    public function test_la_revision_antigua_no_sobrescribe_la_identidad(): void
    {
        $cuenta = $this->abrir();
        $url = '/api/emergencias/'.$cuenta['id'].'/identidad';
        $this->postJson($url, ['revision' => $cuenta['revision'], 'nombres' => 'PRIMER CAMBIO'])->assertOk();
        $this->postJson($url, ['revision' => $cuenta['revision'], 'nombres' => 'CAMBIO OBSOLETO'])->assertConflict();
        $this->getJson('/api/emergencias')->assertJsonPath('cuentas.0.identidad.nombres', 'PRIMER CAMBIO');
    }

    public function test_laboratorio_conserva_su_bandeja_sin_poder_abrir_emergencias(): void
    {
        $this->permisos = ['LABORATORIO_VER'];
        $this->getJson('/api/emergencias/solicitudes-estudios?area=laboratorio')->assertOk();
        $this->postJson('/api/emergencias', ['cubiculo' => '1'])->assertForbidden();
        $this->getJson('/api/emergencias/solicitudes-estudios?area=imagenologia')->assertForbidden();
    }

    public function test_anticipo_sin_consumos_se_aplica_a_cargos_posteriores_sin_cerrar(): void
    {
        $id = $this->abrir()['id'];
        $pago = ['id' => (string) Str::uuid(), 'pagos' => [['metodo' => 'QR', 'monto' => 150]]];
        $this->postJson("/api/emergencias/$id/pagos", $pago)->assertUnprocessable();
        $pago['anticipo'] = true;
        $this->postJson("/api/emergencias/$id/pagos", $pago)->assertOk()->assertJsonPath('resumenCobro.saldoFavor', 150);
        $this->postJson("/api/emergencias/$id/pagos", $pago)->assertOk()->assertJsonCount(1, 'pagos');
        $this->cargo($id);
        $this->getJson('/api/emergencias')->assertJsonPath('cuentas.0.resumenCobro.saldoFavor', 50);
        $this->cargo($id);
        $this->getJson('/api/emergencias')->assertJsonPath('cuentas.0.resumenCobro.saldo', 50)
            ->assertJsonPath('cuentas.0.resumenCobro.saldoFavor', 0)->assertJsonPath('cuentas.0.fin', null);
    }

    public function test_los_pagos_parciales_persisten_y_sus_reintentos_no_duplican_el_cobro(): void
    {
        $id = $this->abrir()['id'];
        $this->cargo($id);
        $pago = ['id' => (string) Str::uuid(), 'pagos' => [['metodo' => 'Efectivo', 'monto' => 40]]];
        $this->postJson("/api/emergencias/$id/pagos", $pago)->assertOk()->assertJsonPath('resumenCobro.pagado', 40)->assertJsonPath('resumenCobro.saldo', 60);
        $this->postJson("/api/emergencias/$id/pagos", $pago)->assertOk()->assertJsonCount(1, 'pagos');
        $this->getJson('/api/emergencias')->assertJsonPath('cuentas.0.resumenCobro.pagado', 40)->assertJsonPath('cuentas.0.resumenCobro.saldo', 60);
        $pago['pagos'][0]['monto'] = 10;
        $this->postJson("/api/emergencias/$id/pagos", $pago)->assertConflict();
        $this->postJson("/api/emergencias/$id/cierre", [...$this->cierre(), 'pago' => ['total' => 60, 'pagos' => [['metodo' => 'QR', 'monto' => 60]]]])->assertOk()->assertJsonPath('resumenCobro.saldo', 0)->assertJsonPath('resumenCobro.pagado', 100);
    }

    public function test_el_cierre_rechaza_importes_negativos_descuentos_y_totales_manipulados(): void
    {
        $id = $this->abrir()['id'];
        $this->cargo($id);
        foreach ([
            ['pagos' => [['metodo' => 'Efectivo', 'monto' => -1]]],
            ['pagos' => [['metodo' => 'Efectivo', 'monto' => 0]]],
            ['pagos' => [['metodo' => 'Efectivo', 'monto' => 100]], 'descuento' => -1],
            ['pagos' => [['metodo' => 'Efectivo', 'monto' => 1]], 'descuento' => 101],
            ['pagos' => [['metodo' => 'Efectivo', 'monto' => 100]], 'total' => 1],
            ['pagos' => [['metodo' => 'QR', 'monto' => 110]]],
            ['pagos' => [['metodo' => 'Efectivo', 'monto' => 1]]],
        ] as $pago) {
            $this->postJson("/api/emergencias/$id/cierre", [...$this->cierre(), 'pago' => $pago])->assertUnprocessable();
        }
        $this->getJson('/api/emergencias')->assertJsonPath('cuentas.0.fin', null)->assertJsonCount(0, 'cuentas.0.pagos');
    }

    public function test_las_horas_completas_suman_el_importe_real_y_el_cambio_se_guarda(): void
    {
        $id = $this->abrir()['id'];
        $this->cargo($id, true);
        $this->getJson('/api/emergencias')->assertJsonPath('cuentas.0.resumenCobro.subtotal', 80);
        $this->postJson("/api/emergencias/$id/cierre", [...$this->cierre(), 'pago' => ['total' => 80, 'pagos' => [['metodo' => 'Efectivo', 'monto' => 100]]]])
            ->assertOk()->assertJsonPath('resumenCobro.pagado', 80)->assertJsonPath('pagos.0.cambio', 20)->assertJsonPath('resumenCobro.saldo', 0);
    }

    public function test_un_paciente_sin_identificar_puede_archivar_su_pdf_y_cerrar(): void
    {
        Storage::fake('local');
        $id = $this->postJson('/api/emergencias', ['cubiculo' => '1'])->assertCreated()->json('id');
        $pdf = UploadedFile::fake()->createWithContent('atencion.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF");
        $documento = $this->postJson("/api/v1/emergencias/$id/reportes", ['archivo' => $pdf, 'titulo' => 'HOJA QA', 'tipo' => 'hoja_atencion_emergencia'])
            ->assertCreated()->assertJsonPath('data.paciente_id', null)->assertJsonPath('data.emergencia_id', $id)->json('data.id');
        $ruta = DB::table('documentos_historia_clinica')->where('id', $documento)->value('ruta');
        Storage::disk('local')->assertExists($ruta);
        $this->postJson("/api/emergencias/$id/cierre", $this->cierre())->assertOk();
        $this->get("/api/v1/documentos-clinicos/$documento/archivo")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    private function traslado(): array
    {
        return ['id' => (string) Str::uuid(), 'sala' => '101', 'fechaIngreso' => '2026-12-07', 'horaIngreso' => '15:00', 'servicio' => 'Internación'];
    }

    public function test_el_traslado_y_su_confirmacion_son_compartidos_y_rechazan_ediciones_obsoletas(): void
    {
        $id = $this->abrir()['id'];
        $datos = $this->traslado();
        $this->postJson("/api/emergencias/$id/traslado-internacion", $datos)->assertCreated()->assertJsonPath('data.estado', 'preinternacion')->assertJsonPath('cuenta.cierre.causaEgreso', 'internacion');
        $this->postJson("/api/emergencias/$id/traslado-internacion", $datos)->assertOk();
        $this->assertDatabaseCount('internaciones_compartidas', 1);
        $this->getJson('/api/internaciones-compartidas')->assertOk()->assertJsonPath('data.0.ci', 'QA123')->assertJsonPath('data.0.compartida', true);
        $url = '/api/internaciones-compartidas/'.$datos['id'];
        $this->patchJson($url, ['revision' => 1, 'estado' => 'confirmada', 'sala' => '101', 'cama' => 'A'])->assertOk()->assertJsonPath('data.revision', 2);
        $this->patchJson($url, ['revision' => 1, 'sala' => '102', 'cama' => 'B'])->assertConflict();
        $this->getJson('/api/internaciones-compartidas')->assertJsonPath('data.0.estado', 'confirmada')->assertJsonPath('data.0.cama', 'A');
        $this->patchJson($url, ['revision' => 2, 'estado' => 'alta'])->assertOk()->assertJsonPath('data.estado', 'alta');
    }

    public function test_un_traslado_fallido_no_cierra_emergencias_y_la_cama_no_admite_dos_pacientes(): void
    {
        $primera = $this->abrir();
        $datos = $this->traslado();
        $this->postJson('/api/emergencias/'.$primera['id'].'/traslado-internacion', $datos)->assertCreated();
        $segunda = $this->abrir('2', 'QA-456');
        $otrosDatos = [...$datos, 'id' => (string) Str::uuid()];
        $this->postJson('/api/emergencias/'.$segunda['id'].'/traslado-internacion', $otrosDatos)->assertConflict();
        $atencionId = DB::table('emergencias')->where('id', $segunda['id'])->value('atencion_id');
        $this->assertDatabaseHas('atenciones', ['id' => $atencionId, 'finalizada_en' => null]);
        $otrosDatos['horaIngreso'] = '16:00';
        $this->postJson('/api/emergencias/'.$segunda['id'].'/traslado-internacion', $otrosDatos)->assertCreated();
        $asignacion = ['revision' => 1, 'estado' => 'confirmada', 'sala' => '101', 'cama' => 'A'];
        $this->patchJson('/api/internaciones-compartidas/'.$datos['id'], $asignacion)->assertOk();
        $this->patchJson('/api/internaciones-compartidas/'.$otrosDatos['id'], $asignacion)->assertConflict();
        $this->assertDatabaseHas('internaciones_compartidas', ['id' => $otrosDatos['id'], 'revision' => 1]);
    }

    public function test_las_camas_uci_del_traslado_se_reservan_en_el_servidor(): void
    {
        $primera = $this->abrir();
        $datos = [...$this->traslado(), 'sala' => 'UCI', 'servicio' => 'UCI'];
        $this->postJson('/api/emergencias/'.$primera['id'].'/traslado-internacion', $datos)->assertUnprocessable();
        $this->postJson('/api/emergencias/'.$primera['id'].'/traslado-internacion', [...$datos, 'cama' => '1'])->assertCreated()->assertJsonPath('data.cama', '1');
        $segunda = $this->abrir('2', 'QA456');
        $datos['id'] = (string) Str::uuid();
        $this->postJson('/api/emergencias/'.$segunda['id'].'/traslado-internacion', [...$datos, 'cama' => '1'])->assertConflict();
        $this->postJson('/api/emergencias/'.$segunda['id'].'/traslado-internacion', [...$datos, 'cama' => '2'])->assertCreated()->assertJsonPath('data.cama', '2');
    }
}
