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
        Schema::table('citas', function (Blueprint $table) {
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->unsignedBigInteger('consultorio_id')->nullable()->index();
            $table->string('consultorio', 150)->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('citas', function (Blueprint $table) {
            $table->dropIndex(['consultorio_id']);
            $table->dropColumn(['consultorio_id', 'sucursal_id']);
        });
    }
};
