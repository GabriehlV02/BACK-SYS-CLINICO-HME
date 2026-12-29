<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'usuarios';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::connection('usuarios')->hasTable('items_inventario')) {
            return;
        }
        Schema::connection('usuarios')->create('clinico_items_almacen_interno', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('item_id')->unique()->constrained('items_inventario')->restrictOnDelete();
            $table->string('tipo', 20);
            $table->boolean('controla_vencimiento')->default(false);
            $table->boolean('controla_lote')->default(false);
            $table->json('caracteristicas');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::connection('usuarios')->dropIfExists('clinico_items_almacen_interno');
    }
};
