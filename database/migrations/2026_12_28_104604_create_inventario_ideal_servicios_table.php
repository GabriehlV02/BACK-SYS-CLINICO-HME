<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('usuarios')->create('clinico_inventario_ideal_servicios', function (Blueprint $table): void {
            $table->id();
            $table->string('area', 40);
            $table->foreignId('item_id')->constrained('items_inventario')->restrictOnDelete();
            $table->decimal('stock_ideal', 18, 3);
            $table->uuid('registrado_por');
            $table->timestamps();
            $table->unique(['area', 'item_id']);
        });
    }

    public function down(): void
    {
        Schema::connection('usuarios')->dropIfExists('clinico_inventario_ideal_servicios');
    }
};
