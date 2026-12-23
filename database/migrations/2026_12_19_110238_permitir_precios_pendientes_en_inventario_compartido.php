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
        foreach (['items_inventario', 'lotes_items'] as $tabla) {
            if (! Schema::connection('usuarios')->hasTable($tabla)) {
                continue;
            }
            DB::connection('usuarios')->statement('ALTER TABLE '.$tabla.' ALTER COLUMN precio_1 DROP NOT NULL, ALTER COLUMN precio_2 DROP NOT NULL, ALTER COLUMN precio_3 DROP NOT NULL');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['items_inventario', 'lotes_items'] as $tabla) {
            if (DB::connection('usuarios')->table($tabla)->whereNull('precio_1')->orWhereNull('precio_2')->orWhereNull('precio_3')->exists()) {
                throw new RuntimeException('Asigna los precios pendientes antes de revertir esta migración.');
            }
        }
        foreach (['items_inventario', 'lotes_items'] as $tabla) {
            DB::connection('usuarios')->statement('ALTER TABLE '.$tabla.' ALTER COLUMN precio_1 SET NOT NULL, ALTER COLUMN precio_2 SET NOT NULL, ALTER COLUMN precio_3 SET NOT NULL');
        }
    }
};
