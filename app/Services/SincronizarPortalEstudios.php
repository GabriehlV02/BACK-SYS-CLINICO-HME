<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class SincronizarPortalEstudios
{
    public function paciente(string $pacienteId): void
    {
        $paciente = DB::table('pacientes')->where('id', $pacienteId)->first();
        if (! $paciente) {
            return;
        }

        $this->enviar('/api/integraciones/pacientes', [
            'paciente_clinico_id' => $paciente->id,
            'nombres' => $paciente->nombres,
            'apellidos' => trim($paciente->apellido_paterno.' '.$paciente->apellido_materno),
            'numero_historia' => null,
            'documento' => strtoupper(trim($paciente->ci)),
            'fecha_nacimiento' => $paciente->fecha_nacimiento,
        ]);
    }

    public function estudio(string $estudioId): void
    {
        $estudio = DB::table('estudios')->where('id', $estudioId)->first();
        if (! $estudio || ! $estudio->paciente_id) {
            return;
        }

        $tabla = 'estudios_'.strtolower($estudio->tipo);
        $detalle = DB::table($tabla)->where('estudio_id', $estudioId)->first();
        $archivos = json_decode($detalle->archivos ?? '[]', true) ?: [];
        $contenido = json_decode($detalle->contenido ?? 'null', true);
        $informe = json_decode($estudio->informe ?? 'null', true);
        $textoInforme = null;

        if (is_array($informe) && isset($informe['nombre'])) {
            $textoInforme = 'Informe publicado: '.$informe['nombre'];
        } elseif (is_string($informe) && trim($informe) !== '') {
            $textoInforme = trim($informe);
        }

        $this->paciente($estudio->paciente_id);
        $this->enviar('/api/integraciones/estudios', [
            'paciente_clinico_id' => $estudio->paciente_id,
            'estudio_clinico_id' => $estudio->id,
            'item_id' => null,
            'codigo' => $estudio->codigo,
            'tipo' => $estudio->tipo,
            'titulo' => $estudio->nombre,
            'estado' => $estudio->estado,
            'informe' => $textoInforme,
            'resultado' => is_array($contenido) ? $contenido : [],
            'archivos' => $archivos,
            'solicitado_en' => $estudio->solicitado_en,
            'realizado_en' => $estudio->realizado_en,
            'publicado_en' => in_array($estudio->estado, ['REALIZADO', 'INFORMADO', 'ENTREGADO'], true)
                ? ($estudio->informado_en ?? $estudio->realizado_en ?? $estudio->updated_at)
                : null,
        ]);
    }

    private function enviar(string $ruta, array $datos): void
    {
        $url = rtrim((string) config('services.estudios.url'), '/');
        $key = (string) config('services.estudios.key');
        if ($url === '' || $key === '') {
            Log::warning('Sincronizacion con portal de estudios omitida: integracion no configurada.');

            return;
        }

        try {
            $respuesta = Http::acceptJson()
                ->withHeader('x-integracion-estudios', $key)
                ->connectTimeout(3)
                ->timeout(10)
                ->post($url.$ruta, $datos);
        } catch (Throwable $error) {
            Log::error('No se pudo sincronizar el portal de estudios.', [
                'ruta' => $ruta,
                'mensaje' => $error->getMessage(),
            ]);

            return;
        }

        if (! $respuesta->successful()) {
            Log::error('El portal de estudios rechazo una sincronizacion.', [
                'ruta' => $ruta,
                'estado' => $respuesta->status(),
                'respuesta' => $respuesta->json(),
            ]);
        }
    }
}
