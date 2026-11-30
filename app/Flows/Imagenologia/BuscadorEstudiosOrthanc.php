<?php

namespace App\Flows\Imagenologia;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class BuscadorEstudiosOrthanc
{
    /** @return list<array<string, mixed>> */
    public function buscar(string $termino = ''): array
    {
        $termino = trim(str_replace(['*', '?', '\\'], '', $termino));
        if ($termino === '') {
            return $this->recientes();
        }
        if (mb_strlen($termino) < 2) {
            return [];
        }
        $resultados = [];
        $consultas = preg_match('/^\d+(?:\.\d+)+$/', $termino)
            ? [['StudyInstanceUID' => $termino]]
            : array_map(fn (string $campo): array => [$campo => '*'.preg_replace('/\s+/', '*', $termino).'*'], ['PatientName', 'PatientID', 'StudyDescription', 'AccessionNumber']);
        if (preg_match('/\d/', $termino) && ! preg_match('/^\d+(?:\.\d+)+$/', $termino)) {
            array_unshift($consultas, ['PatientID' => $termino]);
        }
        foreach ($consultas as $consulta) {
            $estudios = $this->cliente()->post('/tools/find', ['Level' => 'Study', 'Query' => $consulta, 'Expand' => true, 'Limit' => 5])->throw()->json();
            foreach ($estudios as $estudio) {
                $resultados[$estudio['ID']] = $this->presentar($estudio);
                if (count($resultados) === 5) {
                    return array_values($resultados);
                }
            }
        }

        return array_values($resultados);
    }

    /** @return array<string, mixed> */
    public function obtener(string $id): array
    {
        $respuesta = $this->cliente()->get('/studies/'.$id);
        if ($respuesta->status() === 404) {
            throw ValidationException::withMessages(['orthanc_id' => 'El estudio seleccionado ya no existe en Orthanc. Busca y selecciona otro estudio.']);
        }

        return $this->presentar($respuesta->throw()->json());
    }

    /** @return list<array<string, mixed>> */
    private function recientes(): array
    {
        $ultimo = (int) ($this->cliente()->get('/changes', ['last' => 'true'])->throw()->json('Last') ?? 0);
        $resultados = [];
        $vistos = [];
        for ($pagina = 0; $ultimo > 0 && $pagina < 10; $pagina++) {
            $desde = max(0, $ultimo - 1000);
            $cambios = $this->cliente()->get('/changes', ['since' => $desde, 'limit' => 1000])->throw()->json('Changes') ?? [];
            foreach (array_reverse($cambios) as $cambio) {
                if (($cambio['ChangeType'] ?? '') !== 'NewStudy' || isset($vistos[$cambio['ID']])) {
                    continue;
                }
                $vistos[$cambio['ID']] = true;
                $respuesta = $this->cliente()->get('/studies/'.$cambio['ID']);
                if ($respuesta->status() === 404) {
                    continue;
                }
                $resultados[] = $this->presentar($respuesta->throw()->json());
                if (count($resultados) === 5) {
                    return $resultados;
                }
            }
            $ultimo = $desde;
        }

        return $resultados;
    }

    /** @param array<string, mixed> $estudio @return array<string, mixed> */
    private function presentar(array $estudio): array
    {
        $tags = $estudio['MainDicomTags'] ?? [];
        $paciente = $estudio['PatientMainDicomTags'] ?? [];

        return ['id' => $estudio['ID'], 'patientName' => str_replace('^', ' ', $paciente['PatientName'] ?? ''),
            'patientIdDicom' => $paciente['PatientID'] ?? '', 'descripcion' => $tags['StudyDescription'] ?? 'Estudio DICOM',
            'fechaEstudio' => $tags['StudyDate'] ?? '', 'studyInstanceUid' => $tags['StudyInstanceUID'] ?? '',
            'cantidadSeries' => count($estudio['Series'] ?? [])];
    }

    private function cliente(): PendingRequest
    {
        return Http::baseUrl((string) config('orthanc.url'))->acceptJson()->connectTimeout(3)->timeout(8)
            ->withBasicAuth((string) config('orthanc.username'), (string) config('orthanc.password'));
    }
}
