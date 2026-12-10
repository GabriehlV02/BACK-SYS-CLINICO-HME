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
        Schema::table('estudios', function (Blueprint $table): void {
            $table->uuid('paciente_id')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('estudios')->whereNull('paciente_id')->exists()) {
            throw new RuntimeException('Hay estudios de pacientes provisionales. Vincúlalos antes de revertir la migración.');
        }
        Schema::table('estudios', function (Blueprint $table): void {
            $table->uuid('paciente_id')->nullable(false)->change();
        });
    }
};
