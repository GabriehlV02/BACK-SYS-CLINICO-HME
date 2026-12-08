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
        Schema::table('documentos_historia_clinica', function (Blueprint $table): void {
            $table->uuid('paciente_id')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('documentos_historia_clinica')->whereNull('paciente_id')->exists()) {
            throw new RuntimeException('Hay documentos de pacientes sin identificar; no se puede quitar su soporte.');
        }
        Schema::table('documentos_historia_clinica', function (Blueprint $table): void {
            $table->uuid('paciente_id')->nullable(false)->change();
        });
    }
};
