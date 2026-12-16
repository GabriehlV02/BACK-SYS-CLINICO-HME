<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('servicios_atencion_signos')->insert([
            'id' => 'ambulancia',
            'nombre' => 'Ambulancia',
            'descripcion' => 'Almacén e inventario del servicio de Ambulancia.',
        ]);
    }

    public function down(): void
    {
        DB::table('servicios_atencion_signos')->where('id', 'ambulancia')->delete();
    }
};
