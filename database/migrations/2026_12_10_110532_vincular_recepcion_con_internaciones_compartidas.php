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
        Schema::table('internaciones_compartidas', function (Blueprint $table): void {
            $table->uuid('emergencia_id')->nullable()->change();
            $table->foreignUuid('paciente_id')->nullable()->constrained('pacientes')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('internaciones_compartidas', function (Blueprint $table): void {
            $table->uuid('emergencia_id')->nullable(false)->change();
            $table->dropConstrainedForeignId('paciente_id');
        });
    }
};
