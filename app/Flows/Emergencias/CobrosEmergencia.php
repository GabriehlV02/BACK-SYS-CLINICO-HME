<?php

namespace App\Flows\Emergencias;

use Carbon\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CobrosEmergencia
{
    public static function reglas(string $prefijo = ''): array
    {
        return [
            $prefijo.'id' => [$prefijo !== '' ? 'nullable' : 'required', 'uuid'],
            $prefijo.'descuento' => ['sometimes', 'numeric', 'min:0', 'max:99999999', 'decimal:0,2'],
            $prefijo.'total' => ['sometimes', 'numeric', 'min:0', 'max:99999999', 'decimal:0,2'],
            $prefijo.'cambio' => ['sometimes', 'numeric', 'min:0', 'max:99999999', 'decimal:0,2'],
            $prefijo.'pagos' => [$prefijo !== '' ? 'required_with:pago' : 'required', 'array', 'min:1', 'max:10'],
            $prefijo.'pagos.*.metodo' => ['required', 'string', 'in:Efectivo,QR,Tarjeta,Transferencia,EFECTIVO,TARJETA,TRANSFERENCIA'],
            $prefijo.'pagos.*.monto' => ['required', 'numeric', 'gt:0', 'max:99999999', 'decimal:0,2'],
            $prefijo.'pagos.*.referencia' => ['nullable', 'string', 'max:200'],
        ];
    }

    public function importe(array $consumo): float
    {
        $cantidad = (float) ($consumo['cantidad'] ?? 1);
        if (! empty($consumo['porHora'])) {
            $ms = max(0, (int) ($consumo['tiempoAcumuladoMs'] ?? 0));
            if (empty($consumo['fin']) && ! empty($consumo['inicio'])) {
                $ms += max(0, Carbon::parse($consumo['inicio'])->diffInMilliseconds(now(), false));
            } elseif (! isset($consumo['tiempoAcumuladoMs']) && ! empty($consumo['inicio'])) {
                $ms = max(0, Carbon::parse($consumo['inicio'])->diffInMilliseconds(Carbon::parse($consumo['fin']), false));
            }
            $cantidad = ! empty($consumo['cobroHorasEnteras']) ? max(1, ceil($ms / 3600000)) : max(0.5, ceil($ms / 1800000) * 0.5);
        }

        return round((float) ($consumo['precio'] ?? 0) * $cantidad, 2);
    }

    public function resumen(array $ingreso): array
    {
        $subtotal = array_sum(array_map(fn (array $consumo): float => $this->importe($consumo), $ingreso['consumos'] ?? []));
        $descuento = array_sum(array_column($ingreso['pagos'] ?? [], 'descuento'));
        $pagado = array_sum(array_column($ingreso['pagos'] ?? [], 'importe'));

        $neto = round($subtotal - $descuento - $pagado, 2);
        return ['subtotal' => round($subtotal, 2), 'descuento' => round($descuento, 2), 'pagado' => round($pagado, 2),
            'saldo' => max(0, $neto), 'saldoFavor' => max(0, -$neto)];
    }

    public function registrar(array $ingreso, array $datos, ?string $usuarioId, bool $liquidar = false): array
    {
        $id = $datos['id'] ?? (string) Str::uuid();
        foreach ($ingreso['pagos'] ?? [] as $pago) {
            if ($pago['id'] === $id) {
                abort_unless($pago['solicitud'] == $datos, 409, 'Este identificador ya corresponde a otro cobro.');

                return $ingreso;
            }
        }
        $resumen = $this->resumen($ingreso);
        $saldo = (int) round($resumen['saldo'] * 100);
        $descuento = (int) round(($datos['descuento'] ?? 0) * 100);
        $recibido = array_sum(array_map(fn (array $pago): int => (int) round($pago['monto'] * 100), $datos['pagos']));
        $anticipo = ! $liquidar && ($datos['anticipo'] ?? false);
        if ($anticipo && ($descuento || !empty($datos['cambio']))) {
            throw ValidationException::withMessages(['pagos' => 'Un anticipo no admite descuento ni cambio.']);
        }
        if ($descuento > $saldo || (! $liquidar && ! $anticipo && $recibido + $descuento > $saldo) || ($liquidar && $recibido + $descuento < $saldo)) {
            throw ValidationException::withMessages(['pagos' => 'El cobro y descuento deben corresponder al saldo real de la cuenta. Actualiza los cargos.']);
        }
        $cambio = $anticipo ? 0 : max(0, $recibido + $descuento - $saldo);
        $efectivo = array_sum(array_map(fn (array $pago): int => Str::upper($pago['metodo']) === 'EFECTIVO' ? (int) round($pago['monto'] * 100) : 0, $datos['pagos']));
        if ($cambio > $efectivo) {
            throw ValidationException::withMessages(['pagos' => 'Solo el efectivo puede generar cambio.']);
        }
        if (isset($datos['total']) && (int) round($datos['total'] * 100) !== $saldo - $descuento) {
            throw ValidationException::withMessages(['total' => 'El total cambió. Actualiza la cuenta antes de cobrar.']);
        }
        $ingreso['pagos'][] = ['id' => $id, 'importe' => ($recibido - $cambio) / 100, 'descuento' => $descuento / 100,
            'anticipo' => $anticipo, 'cambio' => $cambio / 100, 'metodos' => $datos['pagos'], 'usuarioId' => $usuarioId, 'fecha' => now()->toIso8601String(), 'solicitud' => $datos];

        return $ingreso;
    }
}
