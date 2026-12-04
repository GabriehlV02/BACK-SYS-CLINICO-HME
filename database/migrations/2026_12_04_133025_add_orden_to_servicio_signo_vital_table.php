<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('servicio_signo_vital', function (Blueprint $table) {
            $table->unsignedInteger('orden')->default(0);
        });
        $signos = DB::table('configuracion_signos_vitales')->orderBy('created_at')->orderBy('id')->pluck('id');
        foreach ($signos as $orden => $signo) {
            DB::table('servicio_signo_vital')->where('signo_id', $signo)->update(['orden' => $orden]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('servicio_signo_vital', function (Blueprint $table) {
            $table->dropColumn('orden');
        });
    }
};
