<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach (['servicios_atencion_signos', 'activos_emergencias'] as $nombreTabla) {
            Schema::table($nombreTabla, function (Blueprint $table): void {
                $table->unsignedBigInteger('almacen_id')->nullable();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['servicios_atencion_signos', 'activos_emergencias'] as $nombreTabla) {
            Schema::table($nombreTabla, function (Blueprint $table): void {
                $table->dropColumn('almacen_id');
            });
        }
    }
};
