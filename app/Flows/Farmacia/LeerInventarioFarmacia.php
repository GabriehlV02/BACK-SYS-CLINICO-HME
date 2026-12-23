<?php

namespace App\Flows\Farmacia;

use Carbon\CarbonImmutable;
use Generator;
use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

class LeerInventarioFarmacia
{
    /** @return Generator<int, array<string, string>> */
    public function filas(string $ruta): Generator
    {
        $zip = new ZipArchive;
        if ($zip->open($ruta) !== true) {
            throw new RuntimeException('No se pudo abrir el Excel.');
        }
        try {
            $formatos = [];
            $estilos = $zip->getFromName('xl/styles.xml');
            if ($estilos !== false) {
                $xmlEstilos = $this->xml($estilos);
                $personalizados = [];
                foreach ($xmlEstilos->xpath('//*[local-name()="numFmt"]') as $formato) {
                    $personalizados[(int) $formato['numFmtId']] = (string) $formato['formatCode'];
                }
                foreach ($xmlEstilos->xpath('//*[local-name()="cellXfs"]/*[local-name()="xf"]') as $estilo) {
                    $id = (int) $estilo['numFmtId'];
                    $formatos[] = $personalizados[$id] ?? ($id >= 14 && $id <= 22 ? 'fecha' : '');
                }
            }
            $textos = [];
            $compartidos = $zip->getFromName('xl/sharedStrings.xml');
            if ($compartidos !== false) {
                foreach ($this->xml($compartidos)->xpath('//*[local-name()="si"]') as $texto) {
                    $textos[] = implode('', array_map('strval', $texto->xpath('.//*[local-name()="t"]')));
                }
            }
            $hoja = $zip->getFromName('xl/worksheets/sheet1.xml');
            if ($hoja === false) {
                throw new RuntimeException('Falta la primera hoja del inventario.');
            }
            $encabezado = false;
            foreach ($this->xml($hoja)->xpath('//*[local-name()="sheetData"]/*[local-name()="row"]') as $fila) {
                $valores = [];
                foreach ($fila->xpath('./*[local-name()="c"]') as $celda) {
                    $columna = preg_replace('/\d+/', '', (string) $celda['r']);
                    $valor = (string) ($celda->xpath('./*[local-name()="v"]')[0] ?? '');
                    $valores[$columna] = match ((string) $celda['t']) {
                        's' => $textos[(int) $valor] ?? '',
                        'inlineStr' => implode('', array_map('strval', $celda->xpath('.//*[local-name()="t"]'))),
                        default => $valor,
                    };
                    $formato = $formatos[(int) $celda['s']] ?? '';
                    if (in_array($columna, ['B', 'N'], true) && is_numeric($valor) && preg_match('/[dmy]|fecha/i', $formato)) {
                        if ($columna === 'N' && in_array($formato, ['d/m', 'dd/mm', 'yyyy/m'], true)) {
                            $fecha = CarbonImmutable::create(1899, 12, 30)->addDays((int) $valor);
                            $valores[$columna] = $fecha->format(match ($formato) {
                                'd/m' => 'j/n', 'dd/mm' => 'd/m', default => 'Y/n'
                            });
                        } else {
                            $valores['_fecha_'.$columna] = '1';
                        }
                    }
                    if ($celda->xpath('./*[local-name()="f"]')) {
                        throw new RuntimeException('El inventario debe contener valores, no fórmulas: '.$celda['r']);
                    }
                }
                if (! $encabezado) {
                    if (($valores['B'] ?? '') !== 'Cantidad' || ($valores['F'] ?? '') !== 'Generico' || ($valores['J'] ?? '') !== 'Lote') {
                        throw new RuntimeException('Las columnas no corresponden al inventario de farmacia.');
                    }
                    $encabezado = true;

                    continue;
                }
                if (trim($valores['D'] ?? '') !== '') {
                    yield (int) $fila['r'] => $valores;
                }
            }
        } finally {
            $zip->close();
        }
    }

    private function xml(string $contenido): SimpleXMLElement
    {
        if (stripos($contenido, '<!DOCTYPE') !== false || stripos($contenido, '<!ENTITY') !== false) {
            throw new RuntimeException('El archivo contiene XML no permitido.');
        }

        return new SimpleXMLElement($contenido, LIBXML_NONET);
    }
}
