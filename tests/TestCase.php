<?php

namespace Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    private ?string $esquemaUsuariosDePrueba = null;

    public function createApplication()
    {
        $app = parent::createApplication();
        $principal = $app['db']->connection();
        $compartida = $app['db']->connection('usuarios');

        if ($principal->getDriverName() !== 'sqlite' || $principal->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Las pruebas requieren SQLite en memoria para la base clínica.');
        }
        if ($compartida->getDriverName() !== 'pgsql' || ! preg_match('/(?:^|_)(?:test|qa)(?:_|$)/', $compartida->getDatabaseName())) {
            throw new \RuntimeException('Las pruebas requieren una base PostgreSQL exclusiva de QA o test para usuarios compartidos.');
        }

        $this->esquemaUsuariosDePrueba = 'test_'.bin2hex(random_bytes(8));
        $compartida->statement('CREATE SCHEMA "'.$this->esquemaUsuariosDePrueba.'"');
        $app['config']->set('database.connections.usuarios.search_path', $this->esquemaUsuariosDePrueba);
        $app['db']->purge('usuarios');
        $app['db']->connection('usuarios');

        Schema::connection('usuarios')->create('clinico_solicitudes_insumos', function (Blueprint $table): void {
            $table->uuid('id')->primary();
        });

        RefreshDatabaseState::$migrated = false;

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->beforeApplicationDestroyed(fn () => $this->eliminarEsquemaUsuariosDePrueba());
    }

    protected function aislarUsuarios(): void
    {
        $db = DB::connection('usuarios');
        $db->beginTransaction();
        $esquema = 'fixture_'.bin2hex(random_bytes(8));
        $db->statement('CREATE SCHEMA "'.$esquema.'"');
        $db->statement('SET LOCAL search_path TO "'.$esquema.'"');
        $this->beforeApplicationDestroyed(fn () => DB::purge('usuarios'));
    }

    protected function prepararReferenciasContablesDePrueba(): void
    {
        $schema = Schema::connection('usuarios');
        $schema->create('items_inventario', function (Blueprint $table): void {
            $table->id();
            foreach (['precio_1', 'precio_2', 'precio_3'] as $precio) {
                $table->decimal($precio, 18, 2);
            }
        });
        $schema->create('roles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('codigo')->unique();
            $table->string('nombre');
            $table->text('descripcion')->nullable();
            $table->boolean('activo');
            $table->timestamps();
        });
        $schema->create('sistemas', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('codigo')->unique();
        });
        $schema->create('rol_sistema', function (Blueprint $table): void {
            $table->uuid('rol_id');
            $table->uuid('sistema_id');
            $table->primary(['rol_id', 'sistema_id']);
        });
        foreach (['carritos_venta', 'usuarios_sistema'] as $tabla) {
            Schema::connection('usuarios')->create($tabla, function (Blueprint $table): void {
                $table->uuid('id')->primary();
            });
        }
    }

    protected function prepararAgendaDePrueba(string $nombres = 'Profesional', string $apellidos = 'prueba', ?string $id = null): string
    {
        $schema = Schema::connection('usuarios');
        if (! $schema->hasTable('profesionales')) {
            $schema->create('profesionales', function (Blueprint $t): void {
                $t->uuid('id')->primary();
                $t->uuid('usuario_id')->nullable();
                $t->string('nombres');
                $t->string('apellidos');
                $t->string('tipo');
                $t->text('especialidades');
                $t->string('rol');
                $t->string('matricula');
                $t->boolean('activo');
            });
        }
        if (! $schema->hasTable('sucursales_inventario')) {
            $schema->create('sucursales_inventario', function (Blueprint $t): void {
                $t->id();
                $t->string('nombre');
                $t->boolean('activo');
            });
            $schema->create('consultorios', function (Blueprint $t): void {
                $t->id();
                $t->string('nombre');
                $t->unsignedBigInteger('sucursal_id');
                $t->boolean('activo');
            });
            $schema->create('sucursal_usuario', function (Blueprint $t): void {
                $t->uuid('usuario_id');
                $t->unsignedBigInteger('sucursal_id');
            });
            $schema->create('horarios_profesionales', function (Blueprint $t): void {
                $t->id();
                $t->uuid('profesional_id');
                $t->unsignedTinyInteger('dia_semana');
                $t->time('hora_inicio');
                $t->time('hora_fin');
                $t->unsignedBigInteger('sucursal_id');
                $t->unsignedBigInteger('consultorio_id');
            });
        }
        $db = DB::connection('usuarios');
        $id ??= $db->table('profesionales')->where('nombres', $nombres)->where('apellidos', $apellidos)->value('id') ?? (string) Str::uuid();
        if (! $db->table('profesionales')->where('id', $id)->exists()) {
            $db->table('profesionales')->insert(['id' => $id, 'usuario_id' => (string) Str::uuid(), 'nombres' => $nombres, 'apellidos' => $apellidos, 'tipo' => 'Médico/a', 'especialidades' => '[]', 'rol' => 'Tratante', 'matricula' => 'QA-'.$id, 'activo' => true]);
        }
        $usuario = $db->table('profesionales')->where('id', $id)->value('usuario_id') ?: (string) Str::uuid();
        $db->table('profesionales')->where('id', $id)->update(['usuario_id' => $usuario]);
        if (! $db->table('horarios_profesionales')->where('profesional_id', $id)->exists()) {
            $sede = $db->table('sucursales_inventario')->insertGetId(['nombre' => 'Sucursal QA', 'activo' => true]);
            $sala = $db->table('consultorios')->insertGetId(['nombre' => 'Consultorio QA '.$sede, 'sucursal_id' => $sede, 'activo' => true]);
            $db->table('sucursal_usuario')->insert(['usuario_id' => $usuario, 'sucursal_id' => $sede]);
            foreach (range(1, 7) as $dia) {
                $db->table('horarios_profesionales')->insert(['profesional_id' => $id, 'dia_semana' => $dia, 'hora_inicio' => '00:00', 'hora_fin' => '23:59', 'sucursal_id' => $sede, 'consultorio_id' => $sala]);
            }
        }

        return $id;
    }

    private function eliminarEsquemaUsuariosDePrueba(): void
    {
        if (! $this->app || ! $this->esquemaUsuariosDePrueba) {
            return;
        }

        $conexion = $this->app['db']->connection('usuarios');
        while ($conexion->transactionLevel() > 0) {
            $conexion->rollBack();
        }
        $conexion->statement('SET search_path TO public');
        $conexion->statement('DROP SCHEMA IF EXISTS "'.$this->esquemaUsuariosDePrueba.'" CASCADE');
        $this->esquemaUsuariosDePrueba = null;
    }
}
