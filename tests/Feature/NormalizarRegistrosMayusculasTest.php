<?php

namespace Tests\Feature;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NormalizarRegistrosMayusculasTest extends TestCase
{
    private ?Connection $conexion = null;

    private ?string $esquema = null;

    protected function setUp(): void
    {
        parent::setUp();
        $base = getenv('HME_MAYUSCULAS_TEST_DATABASE') ?: '';
        if (! preg_match('/(?:^|_)(?:test|qa)(?:_|$)/', $base)) {
            $this->markTestSkipped('Requiere PostgreSQL exclusivo de QA en HME_MAYUSCULAS_TEST_DATABASE.');
        }
        $this->esquema = 'mayusculas_test_'.bin2hex(random_bytes(8));
        config(['database.connections.normalizacion_test' => [...config('database.connections.pgsql'), 'url' => null, 'database' => $base]]);
        $conexion = DB::connection('normalizacion_test');
        $conexion->statement('CREATE SCHEMA "'.$this->esquema.'"');
        config(['database.connections.normalizacion_test.search_path' => $this->esquema]);
        DB::purge('normalizacion_test');
        $this->conexion = DB::connection('normalizacion_test');
        config(['mayusculas.textos' => ['datos_normalizacion' => ['nombre', 'descripcion']], 'mayusculas.json' => ['datos_normalizacion' => ['contenido']], 'mayusculas.campos_json' => ['nombre', 'notas', 'planes'], 'mayusculas.listas_json' => []]);
    }

    protected function tearDown(): void
    {
        if ($this->conexion && $this->esquema) {
            $this->conexion->statement('DROP SCHEMA "'.$this->esquema.'" CASCADE');
            DB::purge('normalizacion_test');
        }
        parent::tearDown();
    }

    private function prepararTabla(bool $unico = false): void
    {
        $this->conexion->getSchemaBuilder()->create('datos_normalizacion', function (Blueprint $table) use ($unico): void {
            $table->id();
            $nombre = $table->string('nombre')->nullable();
            if ($unico) {
                $nombre->unique();
            }
            $table->text('descripcion')->nullable();
            $table->string('correo')->nullable();
            $table->string('usuario')->nullable();
            $table->string('password')->nullable();
            $table->string('codigo')->nullable();
            $table->string('ruta')->nullable();
            $table->string('tipo')->nullable();
            $table->string('unidad')->nullable();
            $table->json('contenido')->nullable();
        });
    }

    private function aplicar(): void
    {
        $resultado = Artisan::call('datos:mayusculas', ['--aplicar' => true, '--connection' => 'normalizacion_test', '--verbose' => true]);
        $this->assertSame(0, $resultado, Artisan::output());
    }

    public function test_corrige_historicos_y_nuevas_escrituras_sin_modificar_datos_tecnicos(): void
    {
        $this->prepararTabla();
        $tecnicos = ['correo' => 'MiCorreo@Hospital.bo', 'usuario' => 'Usuario.Mixto', 'password' => '$2y$HashSensible', 'codigo' => 'aBc-09', 'ruta' => 'privado/FotoMixta.jpg', 'tipo' => 'Médico/a', 'unidad' => 'mL'];
        $contenido = ['nombre' => 'José Pérez', 'notas' => 'revisión normal', 'planes' => ['volver mañana'], 'tipo' => 'pendiente', 'id' => 'aBc-09', 'valor' => 1.5, 'normal' => true, 'nulo' => null, 'documentos' => ['nombre' => 'InformeMixto.pdf', 'ruta' => 'AbC.pdf'], 'archivos' => [['nombre' => 'Foto.jpg']]];
        $id = $this->conexion->table('datos_normalizacion')->insertGetId([...$tecnicos, 'nombre' => 'ácido y ñandú', 'descripcion' => 'ver https://Ejemplo.bo/Ruta?a=B y MiCorreo@Hospital.bo mañana', 'contenido' => json_encode($contenido)]);

        $this->aplicar();

        $fila = $this->conexion->table('datos_normalizacion')->find($id);
        $this->assertSame('ÁCIDO Y ÑANDÚ', $fila->nombre);
        $this->assertSame('VER https://Ejemplo.bo/Ruta?a=B Y MiCorreo@Hospital.bo MAÑANA', $fila->descripcion);
        foreach ($tecnicos as $campo => $valor) {
            $this->assertSame($valor, $fila->{$campo});
        }
        $actual = json_decode($fila->contenido, true);
        $this->assertSame('JOSÉ PÉREZ', $actual['nombre']);
        $this->assertSame('REVISIÓN NORMAL', $actual['notas']);
        $this->assertSame(['VOLVER MAÑANA'], $actual['planes']);
        foreach (['tipo', 'id', 'valor', 'normal', 'nulo', 'archivos'] as $campo) {
            $this->assertSame($contenido[$campo], $actual[$campo]);
        }
        $this->assertSame('InformeMixto.pdf', $actual['documentos']['nombre']);
        $this->assertSame('AbC.pdf', $actual['documentos']['ruta']);

        $nuevo = $this->conexion->table('datos_normalizacion')->insertGetId(['nombre' => 'nuevo registro', 'contenido' => json_encode(['notas' => 'sin cambios', 'id' => 'aBc'])]);
        $this->assertSame('NUEVO REGISTRO', $this->conexion->table('datos_normalizacion')->find($nuevo)->nombre);
        $this->conexion->table('datos_normalizacion')->where('id', $nuevo)->update(['nombre' => 'edición posterior', 'descripcion' => null]);
        $this->assertSame('EDICIÓN POSTERIOR', $this->conexion->table('datos_normalizacion')->find($nuevo)->nombre);
        $this->assertNull($this->conexion->table('datos_normalizacion')->find($nuevo)->descripcion);

        $this->aplicar();
        $this->assertSame(0, Artisan::call('datos:mayusculas', ['--connection' => 'normalizacion_test']));
        $this->assertSame(2, $this->conexion->table('datos_normalizacion')->count());
    }

    public function test_vista_previa_no_cambia_registros_ni_instala_reglas(): void
    {
        $this->prepararTabla();
        $this->conexion->table('datos_normalizacion')->insert(['nombre' => 'original']);

        $this->assertSame(0, Artisan::call('datos:mayusculas', ['--connection' => 'normalizacion_test']), Artisan::output());

        $this->conexion->table('datos_normalizacion')->insert(['nombre' => 'nuevo']);
        $this->assertSame(['original', 'nuevo'], $this->conexion->table('datos_normalizacion')->orderBy('id')->pluck('nombre')->all());
        $this->assertNull($this->conexion->scalar("select to_regprocedure('".$this->esquema.".hme_texto_mayusculas(text)')"));
    }

    public function test_normaliza_listas_de_especialidades_sin_cambiar_el_orden(): void
    {
        $this->prepararTabla();
        config(['mayusculas.listas_json' => ['datos_normalizacion.contenido']]);
        $id = $this->conexion->table('datos_normalizacion')->insertGetId(['contenido' => json_encode(['Cardiólogo', 'Pediatría'])]);

        $this->aplicar();

        $this->assertSame(['CARDIÓLOGO', 'PEDIATRÍA'], json_decode($this->conexion->table('datos_normalizacion')->find($id)->contenido, true));
    }

    public function test_normaliza_descripciones_clinicas_serializadas_y_conserva_las_opciones(): void
    {
        $this->prepararTabla();
        config(['mayusculas.campos_json' => ['detalle']]);
        $id = $this->conexion->table('datos_normalizacion')->insertGetId(['contenido' => json_encode(['revision' => [
            'general' => json_encode(['estados' => ['Con dolor'], 'detalle' => 'dolor leve']),
            'respiratorio' => 'Negativo',
            'piel' => 'sin lesiones',
        ]])]);

        $this->aplicar();

        $revision = json_decode($this->conexion->table('datos_normalizacion')->find($id)->contenido, true)['revision'];
        $general = json_decode($revision['general'], true);
        $this->assertSame('DOLOR LEVE', $general['detalle']);
        $this->assertSame(['Con dolor'], $general['estados']);
        $this->assertSame('Negativo', $revision['respiratorio']);
        $this->assertSame('SIN LESIONES', $revision['piel']);
    }

    public function test_rechaza_una_conexion_que_no_es_postgresql(): void
    {
        $this->assertSame(1, Artisan::call('datos:mayusculas'));
    }

    public function test_conflicto_de_unicidad_revierte_todos_los_cambios_sin_eliminar_registros(): void
    {
        $this->prepararTabla(true);
        $this->conexion->table('datos_normalizacion')->insert([['nombre' => 'Mixto'], ['nombre' => 'MIXTO']]);

        $this->assertSame(1, Artisan::call('datos:mayusculas', ['--connection' => 'normalizacion_test', '--aplicar' => true]));

        $this->assertSame(['Mixto', 'MIXTO'], $this->conexion->table('datos_normalizacion')->orderBy('id')->pluck('nombre')->all());
        $this->conexion->table('datos_normalizacion')->insert(['nombre' => 'tercero']);
        $this->assertSame('tercero', $this->conexion->table('datos_normalizacion')->orderByDesc('id')->first()->nombre);
    }
}
