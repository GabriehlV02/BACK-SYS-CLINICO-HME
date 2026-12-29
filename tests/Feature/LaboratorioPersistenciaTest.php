<?php

namespace Tests\Feature;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Http\Middleware\RegistrarAuditoriaAccion;
use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class LaboratorioPersistenciaTest extends TestCase
{
    private function preparar(bool $administrador = true, array $permisos = []): void
    {
        (require database_path('migrations/2026_12_23_145215_create_laboratorio_operacion_tables.php'))->up();
        $this->withoutMiddleware([VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
        $this->actingAs(new GenericUser(['id' => 'qa-operador', 'nombres' => 'Operador', 'apellidos' => 'QA']));
        $this->mock(AccesoCompartido::class, function ($mock) use ($administrador, $permisos): void {
            $mock->shouldReceive('esAdministrador')->andReturn($administrador);
            $mock->shouldReceive('permisos')->andReturn($permisos);
        });
        $this->travelTo(now()->setDate(2026, 12, 23)->setTime(16, 0));
    }

    private function catalogo(): array
    {
        return ['revision' => 0, 'categorias' => [], 'tipos' => [['id' => 'bio', 'codigo' => 'BIO', 'nombre' => 'Bioquímica QA', 'categoriaId' => '', 'tipoMuestra' => 'Sangre', 'descripcion' => '', 'activo' => true, 'mostrarNotas' => true,
            'parametros' => [['id' => 'glucosa', 'nombre' => 'Glucosa', 'tipo' => 'numero', 'unidad' => 'mg/dL', 'referencia' => 'Menor a 140'],
                ['id' => 'mitad', 'nombre' => 'Mitad', 'tipo' => 'numero', 'unidad' => 'mg/dL', 'referencia' => '', 'formula' => ['expresion' => 'A/2', 'decimales' => 2, 'fuentes' => [['variable' => 'A', 'estudioId' => 'bio', 'parametroId' => 'glucosa', 'unidad' => 'mg/dL']]]]]]]];
    }

    private function orden(): array
    {
        $this->putJson('/api/v1/laboratorio/catalogo', $this->catalogo())->assertOk();

        return $this->postJson('/api/v1/laboratorio/solicitudes', ['id' => (string) Str::uuid(), 'paciente' => 'Paciente QA', 'ci' => 'QA-001', 'consultaId' => 'consulta-qa', 'medico' => 'Médico QA', 'origen' => 'ambulatorio', 'estudios' => [['id' => 'bio', 'nombre' => 'Nombre del navegador']]])->assertCreated()->json('data');
    }

    private function muestra(array $orden): array
    {
        return $this->postJson('/api/v1/laboratorio/solicitudes/'.$orden['id'].'/muestra', ['revision' => $orden['revision'], 'tomadaEn' => '2026-12-22T14:00:00Z', 'observaciones' => '', 'muestras' => [['estudioId' => 'bio', 'tipoMuestra' => 'Sangre']], 'registradoPor' => 'Usuario falsificado'])->assertOk()->json('data');
    }

    private function resultados(array $orden, bool $finalizar = false): array
    {
        return ['revision' => $orden['revision'], 'fechaResultado' => '2026-12-22', 'observacion' => 'Resultado QA', 'finalizar' => $finalizar,
            'estudios' => [['id' => 'bio', 'notas' => 'Nota QA', 'metodologia' => 'Método QA', 'resultados' => array_map(fn (array $r): array => ['id' => $r['id'], 'valor' => $r['parametroId'] === 'glucosa' ? '100' : '99999'], $orden['estudios'][0]['resultados'])]]];
    }

    public function test_otra_pc_consulta_la_orden_y_el_servidor_calcula_y_conserva_fecha_y_responsable(): void
    {
        $this->preparar();
        $orden = $this->orden();
        $this->getJson('/api/v1/laboratorio/solicitudes?ci=QA-001')->assertOk()->assertJsonPath('data.0.estudios.0.nombre', 'Bioquímica QA');
        $orden = $this->muestra($orden);
        $this->assertSame('Operador QA', $orden['tomaMuestra']['registradoPor']);
        $resultado = $this->putJson('/api/v1/laboratorio/solicitudes/'.$orden['id'].'/resultados', $this->resultados($orden, true))->assertOk()->assertJsonPath('data.fechaResultado', '2026-12-22')->assertJsonPath('data.estado', 'completado')->assertJsonPath('data.estudios.0.resultados.1.valor', '50.00')->json('data');
        $this->getJson('/api/v1/laboratorio/solicitudes/'.$orden['id'])->assertOk()->assertJsonPath('data.registradoPor', 'Operador QA')->assertJsonPath('data.estudios.0.notas', 'Nota QA')->assertJsonPath('data.tomaMuestra.tomadaEn', '2026-12-22T14:00:00.000000Z');
        $this->assertDatabaseHas('laboratorio_solicitudes', ['id' => $orden['id'], 'estado' => 'completado', 'revision' => 3]);
        $this->putJson('/api/v1/laboratorio/solicitudes/'.$orden['id'].'/resultados', $this->resultados($resultado))->assertUnprocessable();
    }

    public function test_rechaza_resultados_sin_muestra_y_versiones_anteriores_sin_modificar_la_orden(): void
    {
        $this->preparar();
        $orden = $this->orden();
        $ruta = '/api/v1/laboratorio/solicitudes/'.$orden['id'];
        $this->putJson($ruta.'/resultados', $this->resultados($orden))->assertUnprocessable()->assertJsonPath('errors.laboratorio.0', 'Registra primero la toma de muestra antes de cargar resultados.');
        $muestra = $this->muestra($orden);
        $this->putJson($ruta.'/resultados', $this->resultados($orden))->assertConflict();
        $this->assertDatabaseHas('laboratorio_solicitudes', ['id' => $orden['id'], 'revision' => 2]);
        $invalido = $this->resultados($muestra);
        $invalido['fechaResultado'] = '2026-12-21';
        $this->putJson($ruta.'/resultados', $invalido)->assertUnprocessable();
        $invalido['fechaResultado'] = '2026-12-24';
        $this->putJson($ruta.'/resultados', $invalido)->assertUnprocessable();
        $invalido = $this->resultados($muestra);
        $invalido['estudios'][0]['resultados'][0]['id'] = 'ajeno';
        $this->putJson($ruta.'/resultados', $invalido)->assertUnprocessable();
        $this->getJson($ruta)->assertJsonPath('data.estudios.0.resultados.0.valor', '');
    }

    public function test_catalogo_conflictos_formulas_ciclicas_y_copia_historica(): void
    {
        $this->preparar();
        $orden = $this->orden();
        $this->putJson('/api/v1/laboratorio/catalogo', $this->catalogo())->assertConflict();
        $d = $this->catalogo();
        $d['revision'] = 1;
        $d['tipos'][0]['nombre'] = 'Nombre nuevo';
        $this->putJson('/api/v1/laboratorio/catalogo', $d)->assertOk();
        $this->getJson('/api/v1/laboratorio/solicitudes/'.$orden['id'])->assertJsonPath('data.estudios.0.nombre', 'Bioquímica QA');
        $d['revision'] = 2;
        $d['tipos'][0]['parametros'][1]['formula']['fuentes'][0]['parametroId'] = 'mitad';
        $this->putJson('/api/v1/laboratorio/catalogo', $d)->assertUnprocessable();
        $this->getJson('/api/v1/laboratorio/catalogo')->assertJsonPath('data.revision', 2);
    }

    public function test_permiso_de_consulta_no_permite_tomar_muestras_configurar_o_importar(): void
    {
        $this->preparar(false, ['LABORATORIO_VER']);
        $this->getJson('/api/v1/laboratorio/catalogo')->assertOk();
        $this->getJson('/api/v1/laboratorio/solicitudes')->assertOk();
        $this->putJson('/api/v1/laboratorio/catalogo', $this->catalogo())->assertForbidden();
        $this->postJson('/api/v1/laboratorio/solicitudes/'.Str::uuid().'/muestra', [])->assertForbidden();
        $this->postJson('/api/v1/laboratorio/solicitudes/'.Str::uuid().'/revision', [])->assertForbidden();
        $this->postJson('/api/v1/laboratorio/importacion', [])->assertForbidden();
        $this->assertDatabaseCount('laboratorio_solicitudes', 0);
    }

    public function test_importa_historicos_una_vez_y_no_sobrescribe_una_orden_diferente(): void
    {
        $this->preparar();
        $orden = $this->orden();
        DB::table('laboratorio_solicitudes')->delete();
        unset($orden['revision']);
        $orden['estado'] = 'completado';
        $orden['finalizadoEn'] = '2026-12-22T16:00:00Z';
        $d = ['catalogo' => $this->catalogo(), 'solicitudes' => [$orden]];
        $this->postJson('/api/v1/laboratorio/importacion', $d)->assertOk()->assertJsonPath('data.solicitudes', 1);
        $this->postJson('/api/v1/laboratorio/importacion', $d)->assertOk()->assertJsonPath('data.solicitudes', 0);
        $d['solicitudes'][0]['paciente'] = 'No sobrescribir';
        $this->postJson('/api/v1/laboratorio/importacion', $d)->assertConflict();
        $this->getJson('/api/v1/laboratorio/solicitudes/'.$orden['id'])->assertJsonPath('data.paciente', 'Paciente QA')->assertJsonMissingPath('data.tomaMuestra');
        $this->assertDatabaseCount('laboratorio_solicitudes', 1);
    }

    public function test_muestra_futura_y_tipos_incompletos_no_se_guardan(): void
    {
        $this->preparar();
        $orden = $this->orden();
        $d = ['revision' => 1, 'tomadaEn' => '2026-12-24T12:00:00Z', 'observaciones' => '', 'muestras' => [['estudioId' => 'bio', 'tipoMuestra' => 'Sangre']]];
        $ruta = '/api/v1/laboratorio/solicitudes/'.$orden['id'].'/muestra';
        $this->postJson($ruta, $d)->assertUnprocessable();
        $d['tomadaEn'] = '2026-12-22T12:00:00Z';
        $d['muestras'][0]['estudioId'] = 'ajeno';
        $this->postJson($ruta, $d)->assertUnprocessable();
        $this->getJson('/api/v1/laboratorio/solicitudes/'.$orden['id'])->assertJsonMissingPath('data.tomaMuestra')->assertJsonPath('data.revision', 1);
    }

    public function test_importa_estudios_antiguos_con_campos_del_catalogo_sin_perder_resultados(): void
    {
        $this->preparar();
        $orden = $this->orden();
        DB::table('laboratorio_solicitudes')->delete();
        unset($orden['revision']);
        $orden['estudios'][0]['notas'] = 'Nota histórica';
        $orden['estudios'][0]['metodologia'] = 'Método original';
        $orden['estudios'][0]['resultados'][0]['valor'] = '123';
        $original = $orden['estudios'][0];
        $orden['estudios'][0] += ['codigo' => 'BIO', 'tipo' => 'servicio', 'unidad' => '', 'precio' => 50, 'categoria' => 'Laboratorio', 'grupo' => 'Bioquímica', 'tipoServicio' => 'LABORATORIOS'];
        $orden['estudios'][] = [...$orden['estudios'][0], 'id' => 'otro-estudio', 'nombre' => 'Otro examen', 'inventarioId' => 'servicio-2', 'categoriaId' => 'bio', 'descripcion' => 'Catálogo anterior', 'activo' => true, 'parametros' => [['id' => 'duplicado-del-catalogo']]];
        $datos = ['catalogo' => $this->catalogo(), 'solicitudes' => [$orden]];
        $this->postJson('/api/v1/laboratorio/importacion', $datos)->assertOk()->assertJsonPath('data.solicitudes', 1);
        $guardada = $this->getJson('/api/v1/laboratorio/solicitudes/'.$orden['id'])->assertOk()->json('data');
        $this->assertSame($original, $guardada['estudios'][0]);
        $this->assertSame('Otro examen', $guardada['estudios'][1]['nombre']);
        $this->assertArrayNotHasKey('precio', $guardada['estudios'][1]);
        $this->assertArrayNotHasKey('parametros', $guardada['estudios'][1]);
        $this->postJson('/api/v1/laboratorio/importacion', $datos)->assertOk()->assertJsonPath('data.solicitudes', 0);
        $datos['solicitudes'][0]['estudios'][0]['resultados'][0]['valor'] = '999';
        $this->postJson('/api/v1/laboratorio/importacion', $datos)->assertConflict();
        $this->getJson('/api/v1/laboratorio/solicitudes/'.$orden['id'])->assertJsonPath('data.estudios.0.resultados.0.valor', '123');
    }

    public function test_la_importacion_rechaza_estudios_invalidos_y_campos_desconocidos_en_espanol(): void
    {
        $this->preparar();
        $orden = $this->orden();
        DB::table('laboratorio_solicitudes')->delete();
        unset($orden['revision']);
        foreach (['texto-en-lugar-de-estudio', [...$orden['estudios'][0], 'campoDesconocido' => 'No aceptar']] as $invalido) {
            $copia = $orden;
            $copia['id'] = (string) Str::uuid();
            $copia['estudios'][0] = $invalido;
            $this->postJson('/api/v1/laboratorio/importacion', ['catalogo' => $this->catalogo(), 'solicitudes' => [$orden, $copia]])
                ->assertUnprocessable()->assertJsonValidationErrors('estudios.0')
                ->assertJsonFragment(['estudios.0' => ['Un estudio tiene un formato incompatible o campos no reconocidos. No se importaron los registros.']]);
            $this->assertDatabaseCount('laboratorio_solicitudes', 0);
        }
    }

    public function test_equipos_asociaciones_stock_y_consumos_son_persistentes_sin_duplicar_registros(): void
    {
        $this->preparar();
        $orden = $this->orden();
        $equipo = ['id' => (string) Str::uuid(), 'nombre' => 'Analizador QA', 'codigo' => 'QA-001'];
        $insumo = ['id' => (string) Str::uuid(), 'nombre' => 'Reactivo QA', 'unidad' => 'ml'];
        $d = ['revision' => 0, 'equipos' => [$equipo], 'insumos' => [$insumo], 'asociaciones' => [['equipoId' => $equipo['id'], 'insumoId' => $insumo['id']]]];
        $this->putJson('/api/v1/laboratorio/almacen', $d)->assertOk();
        $this->putJson('/api/v1/laboratorio/almacen', $d)->assertConflict();
        $this->getJson('/api/v1/laboratorio/almacen')->assertJsonPath('data.equipos.0.nombre', 'Analizador QA')->assertJsonCount(1, 'data.asociaciones');
        $stock = ['id' => (string) Str::uuid(), 'items' => [['id' => $insumo['id'], 'nombre' => $insumo['nombre'], 'unidad' => 'ml', 'codigo' => 'QA-002', 'cantidad' => 2]]];
        $this->postJson('/api/v1/laboratorio/stock', $stock)->assertCreated();
        $this->postJson('/api/v1/laboratorio/stock', $stock)->assertCreated();
        $this->getJson('/api/v1/laboratorio/almacen')->assertJsonCount(1, 'data.solicitudesStock');
        $uso = ['revision' => 1, 'id' => (string) Str::uuid(), 'equipoId' => $equipo['id'], 'insumoId' => $insumo['id'], 'cantidad' => 1.5];
        $ruta = '/api/v1/laboratorio/solicitudes/'.$orden['id'].'/recursos';
        $this->postJson($ruta, $uso)->assertOk()->assertJsonPath('data.recursos.0.insumo.nombre', 'Reactivo QA')->assertJsonPath('data.recursos.0.registradoPor', 'Operador QA');
        $this->postJson($ruta, $uso)->assertOk()->assertJsonCount(1, 'data.recursos');
        $this->postJson($ruta, [...$uso, 'lote' => 'OTRO'])->assertConflict();
        $this->postJson($ruta, [...$uso, 'vencimiento' => '2020-01-01'])->assertUnprocessable();
        $uso['id'] = (string) Str::uuid();
        $this->postJson($ruta, $uso)->assertConflict();
        $this->assertDatabaseHas('laboratorio_solicitudes', ['id' => $orden['id'], 'revision' => 2]);
    }

    public function test_guardar_borrador_con_formula_incompleta_no_finaliza_y_una_division_por_cero_se_rechaza(): void
    {
        $this->preparar();
        $orden = $this->muestra($this->orden());
        $d = $this->resultados($orden);
        $d['estudios'][0]['resultados'][0]['valor'] = '';
        $ruta = '/api/v1/laboratorio/solicitudes/'.$orden['id'].'/resultados';
        $orden = $this->putJson($ruta, $d)->assertOk()->assertJsonPath('data.estudios.0.resultados.1.valor', '')->json('data');
        $d['revision'] = $orden['revision'];
        $d['finalizar'] = true;
        $this->putJson($ruta, $d)->assertUnprocessable();
        $this->assertDatabaseHas('laboratorio_solicitudes', ['id' => $orden['id'], 'estado' => 'en_proceso']);
        $catalogo = $this->catalogo();
        $catalogo['revision'] = 1;
        $catalogo['tipos'][0]['parametros'][1]['formula']['expresion'] = 'A/(A-1)';
        $this->putJson('/api/v1/laboratorio/catalogo', $catalogo)->assertOk();
        $nueva = $this->postJson('/api/v1/laboratorio/solicitudes', ['id' => (string) Str::uuid(), 'paciente' => 'Paciente QA', 'ci' => 'QA-001', 'consultaId' => 'division-qa', 'medico' => 'Médico QA', 'origen' => 'ambulatorio', 'estudios' => [['id' => 'bio', 'nombre' => 'Bioquímica QA']]])->assertCreated()->json('data');
        $nueva = $this->muestra($nueva);
        $final = $this->resultados($nueva, true);
        $final['estudios'][0]['resultados'][0]['valor'] = '1';
        $this->putJson('/api/v1/laboratorio/solicitudes/'.$nueva['id'].'/resultados', $final)->assertUnprocessable();
        $this->assertDatabaseHas('laboratorio_solicitudes', ['id' => $nueva['id'], 'revision' => 2, 'estado' => 'en_proceso']);
    }

    public function test_reintentar_crear_la_misma_orden_no_duplica_los_estudios(): void
    {
        $this->preparar();
        $orden = $this->orden();
        $datos = collect($orden)->only(['id', 'paciente', 'ci', 'consultaId', 'medico', 'origen'])->all();
        $datos['estudios'] = [['id' => 'bio', 'nombre' => 'Bioquímica QA']];
        $this->postJson('/api/v1/laboratorio/solicitudes', $datos)->assertCreated()->assertJsonPath('data.id', $orden['id']);
        $datos['id'] = (string) Str::uuid();
        $this->postJson('/api/v1/laboratorio/solicitudes', $datos)->assertCreated()->assertJsonPath('data.id', $orden['id']);
        $this->assertDatabaseCount('laboratorio_solicitudes', 1);
    }

    public function test_consultorio_recupera_solo_ordenes_del_paciente_y_descarta_ci_ambiguo(): void
    {
        $this->preparar();
        $orden = $this->orden();
        $paciente = (string) Str::uuid();
        $otro = (string) Str::uuid();
        DB::statement('CREATE TABLE pacientes (id text primary key, ci text)');
        DB::table('pacientes')->insert(['id' => $paciente, 'ci' => $orden['ci']]);
        $url = '/api/v1/laboratorio/solicitudes?pacienteId='.$paciente;
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        DB::table('pacientes')->insert(['id' => $otro, 'ci' => $orden['ci']]);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        DB::table('laboratorio_solicitudes')->update(['contenido' => json_encode([...$orden, 'pacienteId' => $paciente], JSON_THROW_ON_ERROR)]);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/laboratorio/solicitudes?pacienteId='.$otro)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_examen_sin_configurar_no_admite_muestra_hasta_vincular_catalogo(): void
    {
        $this->preparar();
        $url = '/api/v1/laboratorio/solicitudes';
        $datos = ['id' => (string) Str::uuid(), 'paciente' => 'Paciente QA', 'ci' => 'QA-001', 'consultaId' => 'emergencia-qa',
            'medico' => 'Médico QA', 'origen' => 'ambulatorio', 'estudios' => [['id' => 'bio', 'nombre' => 'Bioquímica QA']]];
        $orden = $this->postJson($url, $datos)->assertCreated()->assertJsonPath('data.estudios.0.sinConfigurar', true)->assertJsonCount(0, 'data.estudios.0.resultados')->json('data');
        $this->postJson($url.'/'.$orden['id'].'/muestra', ['revision' => 1, 'tomadaEn' => '2026-12-22T14:00:00Z', 'observaciones' => '', 'muestras' => [['estudioId' => 'bio', 'tipoMuestra' => 'Sangre']]])->assertUnprocessable();
        $this->putJson('/api/v1/laboratorio/catalogo', $this->catalogo())->assertOk();
        $procesada = $this->muestra($orden);
        $this->assertArrayNotHasKey('sinConfigurar', $procesada['estudios'][0]);
        $this->assertCount(2, $procesada['estudios'][0]['resultados']);
        $this->assertTrue(Str::isUuid($procesada['tomaMuestra']['id']));
    }

    public function test_revision_de_informe_archiva_los_valores_y_requiere_nueva_toma_tras_rechazo(): void
    {
        $this->preparar();
        $orden = $this->muestra($this->orden());
        $url = '/api/v1/laboratorio/solicitudes/'.$orden['id'];
        $final = $this->putJson($url.'/resultados', $this->resultados($orden, true))->assertOk()->json('data');
        $datos = ['revision' => $final['revision'], 'motivo' => 'Corrección de QA', 'accion' => 'corregir'];
        $actual = $this->postJson($url.'/revision', $datos)->assertOk()->assertJsonPath('data.estado', 'en_proceso')->assertJsonMissingPath('data.finalizadoEn')->assertJsonMissingPath('data.versionesAnteriores')->json('data');
        $this->postJson($url.'/revision', $datos)->assertConflict();
        $registro = json_decode(DB::table('laboratorio_solicitudes')->value('contenido'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($final['estudios'], $registro['versionesAnteriores'][0]['estudios']);
        $nueva = $this->postJson($url.'/revision', [...$datos, 'revision' => $actual['revision'], 'accion' => 'rechazar_muestra'])->assertOk()->assertJsonPath('data.estado', 'pendiente')->assertJsonMissingPath('data.tomaMuestra')->assertJsonPath('data.estudios.0.resultados.0.valor', '')->json('data');
        $this->putJson($url.'/resultados', $this->resultados($nueva, true))->assertUnprocessable();
        $this->postJson($url.'/revision', [...$datos, 'revision' => $nueva['revision'], 'accion' => 'anular'])->assertOk()->assertJsonPath('data.estado', 'anulado');
    }

    public function test_sincronizacion_incremental_y_privacidad_de_recepcion(): void
    {
        $this->preparar();
        $orden = $this->orden();
        $url = '/api/v1/laboratorio/solicitudes';
        $this->travel(15)->seconds();
        $corte = $this->getJson($url)->assertOk()->json('corte');
        $this->getJson($url.'?desde='.urlencode($corte))->assertOk()->assertJsonCount(0, 'data');
        $this->muestra($orden);
        $this->getJson($url.'?desde='.urlencode($corte))->assertOk()->assertJsonPath('data.0.revision', 2);
        $acceso = $this->mock(AccesoCompartido::class);
        $acceso->shouldReceive('esAdministrador')->andReturn(false);
        $acceso->shouldReceive('permisos')->andReturn(['RECEPCION_CAJA_VER']);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data.0.estudios.0.resultados')->assertJsonMissingPath('data.0.tomaMuestra');
        $this->getJson($url.'/'.$orden['id'])->assertOk()->assertJsonCount(0, 'data.estudios.0.resultados');
    }

    public function test_sin_sesion_no_puede_leer_datos_de_laboratorio(): void
    {
        $this->getJson('/api/v1/laboratorio/solicitudes')->assertUnauthorized();
        $this->putJson('/api/v1/laboratorio/catalogo', [])->assertUnauthorized();
    }
}
