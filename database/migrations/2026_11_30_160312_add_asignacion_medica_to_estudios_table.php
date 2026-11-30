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
        Schema::table('estudios', function (Blueprint $table) {
            $table->uuid('medico_informante_id')->nullable();
            $table->string('medico_informante_nombre', 180)->nullable();
            $table->uuid('asignado_por')->nullable();
            $table->timestamp('asignado_en')->nullable();
            $table->index(['medico_informante_id', 'estado']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('estudios', function (Blueprint $table) {
            $table->dropIndex(['medico_informante_id', 'estado']);
            $table->dropColumn(['medico_informante_id', 'medico_informante_nombre', 'asignado_por', 'asignado_en']);
        });
    }
};
