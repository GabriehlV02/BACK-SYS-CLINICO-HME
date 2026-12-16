<?php

namespace App\Flows\Autenticacion\Http;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class Biometria
{
    private function clave(): string
    {
        $clave = base64_decode((string) config('biometria.clave'), true);
        abort_unless($clave !== false && strlen($clave) >= 32, 503, 'El servicio de huellas aún no está configurado en este equipo.');

        return $clave;
    }

    public function reto(string $operacion, string $origen, ?string $actor = null, ?int $indice = null, ?string $destino = null, ?string $registro = null): array
    {
        $clave = $this->clave();
        abort_unless(in_array($origen, config('biometria.origenes'), true), 422, 'Origen biométrico no autorizado.');
        $ticket = ['id' => (string) Str::uuid(), 'operacion' => $operacion, 'origen' => $origen,
            'actor' => $actor, 'indice' => $indice, 'destino' => $destino, 'registro' => $registro,
            'estacion' => config('biometria.estacion'), 'exp' => time() + 600];
        $datos = base64_encode(json_encode($ticket, JSON_THROW_ON_ERROR));
        Cache::put('biometria:'.$ticket['id'], $datos, 600);

        return ['datos' => $datos, 'firma' => hash_hmac('sha256', 'ticket.'.$datos, $clave)];
    }

    public function verificar(array $captura, string $operacion): array
    {
        $clave = $this->clave();
        abort_unless(isset($captura['datos'], $captura['firma']) && is_string($captura['datos']) && is_string($captura['firma'])
            && strlen($captura['datos']) < 8192 && hash_equals(hash_hmac('sha256', 'resultado.'.$captura['datos'], $clave), $captura['firma']), 422, 'La captura de huella no es válida.');
        $resultado = json_decode(base64_decode($captura['datos'], true) ?: '', true);
        abort_unless(is_array($resultado) && isset($resultado['ticket']['datos'], $resultado['ticket']['firma'], $resultado['identidad'], $resultado['dedo']), 422, 'Captura incompleta.');
        $ticket = $resultado['ticket'];
        abort_unless(is_string($ticket['datos']) && is_string($ticket['firma'])
            && hash_equals(hash_hmac('sha256', 'ticket.'.$ticket['datos'], $clave), $ticket['firma']), 422, 'La solicitud biométrica no es válida.');
        $reto = json_decode(base64_decode($ticket['datos'], true) ?: '', true);
        abort_unless(is_array($reto) && ($reto['operacion'] ?? null) === $operacion && ($reto['exp'] ?? 0) >= time()
            && ($reto['estacion'] ?? null) === config('biometria.estacion') && Str::isUuid($reto['id'] ?? '')
            && Cache::get('biometria:'.$reto['id']) === $ticket['datos'], 422, 'La captura venció o ya fue utilizada. Vuelve a capturar la huella.');
        abort_unless(is_string($resultado['identidad']) && Str::isUuid($resultado['identidad'])
            && is_int($resultado['dedo']) && $resultado['dedo'] >= 1 && $resultado['dedo'] <= 10, 422, 'Identidad biométrica no válida.');

        return [...$reto, 'identidad' => strtolower($resultado['identidad']), 'dedo' => $resultado['dedo']];
    }

    public function consumir(array $captura): void
    {
        abort_unless(Cache::pull('biometria:'.$captura['id']) !== null, 422, 'La captura ya fue utilizada.');
    }
}
