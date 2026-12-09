<?php

namespace Tests\Feature;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Http\Middleware\RegistrarAuditoriaAccion;
use App\Http\Middleware\VerificarSesionCompartida;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MovimientosPacienteTest extends TestCase
{
    private const PACIENTE = '11111111-1111-4111-8111-111111111111';

    private bool $permitido = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([VerificarSesionCompartida::class, RegistrarAuditoriaAccion::class]);
        $this->actingAs(new GenericUser(['id' => 'usuario-qa']));
        foreach (['pacientes (id text primary key)', 'atenciones (id text primary key, paciente_id text, iniciada_en text)', 'emergencias (id text primary key, atencion_id text, codigo_emergencia text, datos_ingreso text)'] as $tabla) {
            DB::statement('CREATE TABLE '.$tabla);
        }
        DB::table('pacientes')->insert(['id' => self::PACIENTE]);
        $db = DB::connection('usuarios');
        foreach ([
            'clientes (id text primary key, paciente_id text)',
            'carritos_venta (id text primary key, cliente_id text, codigo text, total numeric, descuento numeric, estado text, cobrada_en timestamp, created_at timestamp, observaciones text)',
            'carrito_venta_detalles (id text primary key, carrito_venta_id text, nombre_item text, cantidad numeric, total numeric)',
            'ventas_clinicas_solicitudes (venta_id text primary key, pagos text, cambio numeric)',
        ] as $tabla) {
            $db->statement('CREATE TABLE '.$tabla);
        }
        $db->table('clientes')->insert(['id' => 'cliente-qa', 'paciente_id' => self::PACIENTE]);
        $mock = $this->mock(AccesoCompartido::class);
        $mock->shouldReceive('conexion')->andReturn($db);
        $mock->shouldReceive('exigir')->with('usuario-qa', 'PACIENTES_VER')->andReturnUsing(function (): void {
            abort_unless($this->permitido, 403);
        });
    }

    private function venta(string $id, string $estado = 'COMPLETADA', float $total = 90): void
    {
        $db = DB::connection('usuarios');
        $db->table('carritos_venta')->insert(['id' => $id, 'cliente_id' => 'cliente-qa', 'codigo' => 'VTA-'.$id, 'total' => $total, 'descuento' => 10, 'estado' => $estado, 'cobrada_en' => now(), 'created_at' => now(), 'observaciones' => 'Origen: farmacia']);
        $db->table('carrito_venta_detalles')->insert(['id' => 'detalle-'.$id, 'carrito_venta_id' => $id, 'nombre_item' => 'MEDICAMENTO QA', 'cantidad' => 2, 'total' => $total + 10]);
    }

    public function test_integra_ventas_consumos_emergencias_pagos_y_descuentos_sin_contar_el_cambio(): void
    {
        $this->venta('1');
        DB::connection('usuarios')->table('ventas_clinicas_solicitudes')->insert(['venta_id' => '1', 'pagos' => json_encode([['metodo' => 'Efectivo', 'monto' => 70], ['metodo' => 'QR', 'monto' => 30]]), 'cambio' => 10]);
        DB::table('atenciones')->insert(['id' => 'atencion-qa', 'paciente_id' => self::PACIENTE, 'iniciada_en' => now()]);
        DB::table('emergencias')->insert(['id' => 'emergencia-qa', 'atencion_id' => 'atencion-qa', 'codigo_emergencia' => 'EM-QA', 'datos_ingreso' => json_encode([
            'consumos' => [['id' => 'monitor', 'nombre' => 'MONITOR', 'precio' => 40, 'porHora' => true, 'cobroHorasEnteras' => true, 'tiempoAcumuladoMs' => 7200000, 'fin' => now()->toIso8601String()], ['id' => 'insumo', 'nombre' => 'INSUMO', 'precio' => 10, 'cantidad' => 2]],
            'pagos' => [['id' => 'pago-qa', 'importe' => 70, 'descuento' => 10, 'fecha' => now()->toIso8601String(), 'metodos' => [['metodo' => 'QR', 'monto' => 70]]]],
        ])]);
        $respuesta = $this->getJson('/api/v1/pacientes/'.self::PACIENTE.'/movimientos')->assertOk()->assertJsonCount(5, 'data')
            ->assertJsonPath('resumen.consumido', 200)->assertJsonPath('resumen.pagado', 160)->assertJsonPath('resumen.descuentos', 20)->assertJsonPath('resumen.saldo', 20);
        $pago = collect($respuesta->json('data'))->firstWhere('id', 'pago-venta-1');
        $this->assertSame(60, $pago['desglosePagos'][0]['importe']);
        $this->assertSame(30, $pago['desglosePagos'][1]['importe']);
    }

    public function test_excluye_preventas_anulaciones_y_otros_pacientes(): void
    {
        $this->venta('anulada', 'ANULADA');
        $this->venta('borrador', 'BORRADOR');
        $this->venta('ajena');
        DB::connection('usuarios')->table('clientes')->where('id', 'cliente-qa')->update(['paciente_id' => 'otro-paciente']);
        $this->getJson('/api/v1/pacientes/'.self::PACIENTE.'/movimientos')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('resumen.saldo', 0);
    }

    public function test_pagina_sin_perder_totales_y_no_registra_nuevos_cobros(): void
    {
        for ($indice = 0; $indice < 26; $indice++) {
            $this->venta((string) $indice);
        }
        $this->getJson('/api/v1/pacientes/'.self::PACIENTE.'/movimientos')->assertOk()->assertJsonCount(50, 'data')->assertJsonPath('total', 52)->assertJsonPath('last_page', 2)->assertJsonPath('resumen.consumido', 2600)->assertJsonPath('resumen.pagado', 2340)->assertJsonPath('resumen.saldo', 0);
        $this->getJson('/api/v1/pacientes/'.self::PACIENTE.'/movimientos?page=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('resumen.pagado', 2340);
        $this->assertDatabaseCount('ventas_clinicas_solicitudes', 0, 'usuarios');
    }

    public function test_exige_permiso_y_paciente_existente(): void
    {
        $this->permitido = false;
        $this->getJson('/api/v1/pacientes/'.self::PACIENTE.'/movimientos')->assertForbidden();
        $this->permitido = true;
        $this->getJson('/api/v1/pacientes/22222222-2222-4222-8222-222222222222/movimientos')->assertNotFound();
        $this->getJson('/api/v1/pacientes/'.self::PACIENTE.'/movimientos?page=0')->assertUnprocessable();
    }
}
