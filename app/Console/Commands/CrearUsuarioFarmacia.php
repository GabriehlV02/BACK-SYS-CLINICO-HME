<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

#[Signature('usuarios:crear-farmacia {--password= : Contraseña inicial} {--sucursal=HOSPITAL : Nombre de la sucursal} {--actualizar-existente : Restringe la cuenta farmacia existente y cambia su contraseña}')]
#[Description('Crea farmacia con acceso exclusivo al almacén Farmacia y sin privilegios de administrador')]
class CrearUsuarioFarmacia extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $password = $this->option('password');
        if (! is_string($password) || strlen($password) < 8) {
            $this->error('Indica una contraseña de al menos ocho caracteres con --password.');

            return self::FAILURE;
        }
        $db = DB::connection('usuarios');
        try {
            $almacen = $db->transaction(function () use ($db, $password): object {
                $existente = $db->table('usuarios_sistema')->where('usuario', 'farmacia')->lockForUpdate()->first();
                if ($existente && ! $this->option('actualizar-existente')) {
                    throw new RuntimeException('El usuario farmacia ya existe. No se modificó su contraseña ni sus permisos.');
                }
                $almacenes = $db->table('almacenes_inventario as a')->join('sucursales_inventario as s', 's.id', '=', 'a.sucursal_id')
                    ->where('a.activo', true)->where('s.activo', true)
                    ->whereRaw('UPPER(TRIM(a.nombre)) IN (?, ?)', ['FARMACIA', 'ALMACEN DE FARMACIA'])
                    ->whereRaw('UPPER(TRIM(s.nombre)) = ?', [Str::upper(trim((string) $this->option('sucursal')))])
                    ->get(['a.id', 'a.nombre', 'a.sucursal_id', 's.nombre as sucursal']);
                if ($almacenes->count() !== 1) {
                    throw new RuntimeException('Debe existir un único almacén activo llamado Farmacia en la sucursal seleccionada.');
                }
                $sistema = $db->table('sistemas')->where('codigo', 'CLINICO')->where('activo', true)->value('id');
                if (! $sistema) {
                    throw new RuntimeException('El sistema CLINICO no está habilitado.');
                }
                $rol = $db->table('roles')->where('codigo', 'ALMACEN_FARMACIA')->first();
                if ($rol && (! $rol->activo || $db->table('permiso_rol')->where('rol_id', $rol->id)->exists()
                    || $db->table('rol_sistema')->where('rol_id', $rol->id)->where('sistema_id', '!=', $sistema)->exists())) {
                    throw new RuntimeException('El rol reservado de Farmacia tiene una configuración incompatible. No se modificó.');
                }
                $rolId = $rol->id ?? (string) Str::uuid();
                if (! $rol) {
                    $db->table('roles')->insert(['id' => $rolId, 'codigo' => 'ALMACEN_FARMACIA', 'nombre' => 'Almacen de farmacia',
                        'descripcion' => 'Solo consulta y registro de ítems en su almacén de Farmacia.', 'activo' => true, 'created_at' => now(), 'updated_at' => now()]);
                }
                $db->table('rol_sistema')->insertOrIgnore(['rol_id' => $rolId, 'sistema_id' => $sistema]);
                $almacen = $almacenes->first();
                $usuarioId = $existente->id ?? (string) Str::uuid();
                $datos = [
                    'tipo_usuario' => 'EMPRESA', 'password' => Hash::make($password),
                    'rol' => 'Almacen de farmacia', 'estado' => 'ACTIVO', 'sucursal' => $almacen->sucursal,
                    'almacenes' => json_encode([$almacen->nombre], JSON_THROW_ON_ERROR), 'cajas' => '[]',
                    'updated_at' => now(),
                ];
                if ($existente) {
                    $db->table('usuarios_sistema')->where('id', $usuarioId)->update($datos);
                    foreach (['rol_usuario', 'sucursal_usuario', 'almacen_usuario'] as $tabla) {
                        $db->table($tabla)->where('usuario_id', $usuarioId)->delete();
                    }
                } else {
                    $db->table('usuarios_sistema')->insert([...$datos,
                        'id' => $usuarioId, 'usuario' => 'farmacia', 'nombres' => 'Farmacia', 'apellidos' => 'Hospital',
                        'ci' => null, 'correo' => 'farmacia@hme.invalid', 'created_at' => now(),
                    ]);
                }
                $db->table('rol_usuario')->insert(['usuario_id' => $usuarioId, 'rol_id' => $rolId]);
                $db->table('sucursal_usuario')->insert(['usuario_id' => $usuarioId, 'sucursal_id' => $almacen->sucursal_id]);
                $db->table('almacen_usuario')->insert(['usuario_id' => $usuarioId, 'almacen_id' => $almacen->id]);

                return $almacen;
            }, 3);
        } catch (RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
        $this->info('Cuenta farmacia configurada. Almacén: '.$almacen->nombre.'; sucursal: '.$almacen->sucursal.'.');

        return self::SUCCESS;
    }
}
