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
            $table->string('tipo', 120)->default('Sin clasificar')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('activos_emergencias', function (Blueprint $table) {
            $table->dropColumn('tipo');
        });
    }
};
