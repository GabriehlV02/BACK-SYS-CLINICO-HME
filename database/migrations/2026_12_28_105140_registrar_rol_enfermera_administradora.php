<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection('usuarios');
        $db->transaction(function () use ($db): void {
            $db->table('roles')->insertOrIgnore([
                'id' => (string) Str::uuid(), 'codigo' => 'ENFERMERA_ADMINISTRADORA',
                'nombre' => 'Enfermera administradora', 'descripcion' => 'Define el listado de insumos y stock ideal por servicio.',
                'activo' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $rol = $db->table('roles')->where('codigo', 'ENFERMERA_ADMINISTRADORA')->value('id');
            $sistema = $db->table('sistemas')->where('codigo', 'CLINICO')->value('id');
            if ($sistema !== null) {
                $db->table('rol_sistema')->insertOrIgnore(['rol_id' => $rol, 'sistema_id' => $sistema]);
            }
        });
    }

    public function down(): void {}
};
