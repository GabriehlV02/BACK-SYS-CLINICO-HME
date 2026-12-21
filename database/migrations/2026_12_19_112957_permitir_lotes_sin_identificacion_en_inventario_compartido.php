<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'usuarios';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::connection('usuarios')->hasTable('lotes_items')) {
            DB::connection('usuarios')->statement('ALTER TABLE lotes_items ALTER COLUMN numero DROP NOT NULL, ALTER COLUMN clave DROP NOT NULL');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::connection('usuarios')->hasTable('lotes_items')) {
            return;
        }
        if (DB::connection('usuarios')->table('lotes_items')->whereNull('numero')->orWhereNull('clave')->exists()) {
            throw new RuntimeException('Identifica los lotes pendientes antes de revertir esta migración.');
        }
        DB::connection('usuarios')->statement('ALTER TABLE lotes_items ALTER COLUMN numero SET NOT NULL, ALTER COLUMN clave SET NOT NULL');
    }
};
