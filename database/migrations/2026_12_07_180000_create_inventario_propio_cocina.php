<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cocina_productos', function (Blueprint $table): void {
            $table->id();
            $table->string('nombre', 180);
            $table->decimal('stock', 14, 3);
            $table->decimal('precio_compra', 12, 2);
            $table->decimal('precio_venta', 12, 2);
            $table->string('foto')->nullable();
            $table->timestamps();
        });
        Schema::create('cocina_ventas_propias', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('solicitud_id')->unique();
            $table->string('huella', 64);
            $table->string('codigo', 50)->unique();
            $table->decimal('total', 14, 2);
            $table->boolean('a_cuenta');
            $table->string('metodo', 30)->nullable();
            $table->uuid('usuario_deudor_id')->nullable()->index();
            $table->string('nombre_personal')->nullable();
            $table->uuid('creado_por');
            $table->json('detalles');
            $table->timestamps();
        });
        Schema::create('cocina_movimientos_propios', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('producto_id')->constrained('cocina_productos');
            $table->string('tipo', 20);
            $table->uuid('solicitud_id')->nullable()->unique();
            $table->string('huella', 64)->nullable();
            $table->decimal('cantidad', 14, 3);
            $table->decimal('precio_unitario', 12, 2);
            $table->decimal('precio_venta', 12, 2);
            $table->decimal('stock_anterior', 14, 3);
            $table->decimal('stock_resultante', 14, 3);
            $table->uuid('venta_id')->nullable();
            $table->uuid('creado_por');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cocina_movimientos_propios');
        Schema::dropIfExists('cocina_ventas_propias');
        Schema::dropIfExists('cocina_productos');
    }
};
