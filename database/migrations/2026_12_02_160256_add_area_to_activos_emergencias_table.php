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
        Schema::table('activos_emergencias', function (Blueprint $table) {
            $table->string('area', 40)->default('emergencias');
            $table->index(['area', 'nombre']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('activos_emergencias', function (Blueprint $table) {
            $table->dropIndex(['area', 'nombre']);
            $table->dropColumn('area');
        });
    }
};
