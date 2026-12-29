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
        Schema::table('laboratorio_solicitudes', function (Blueprint $table): void {
            $table->index(['updated_at', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('laboratorio_solicitudes', function (Blueprint $table): void {
            $table->dropIndex(['updated_at', 'id']);
        });
    }
};
