<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('laboratorio_referencias', function (Blueprint $table): void {
            $table->string('empresa', 150)->default('');
            $table->text('descripcion')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('laboratorio_referencias', function (Blueprint $table): void {
            $table->dropColumn(['empresa', 'descripcion']);
        });
    }
};
