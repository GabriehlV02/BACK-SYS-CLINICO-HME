<?php

namespace App\Flows\Farmacia;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use RuntimeException;

class PrepararMedicamentoExcel
{
    /** @param array<string, string> $fila @return array<string, mixed> */
    public function preparar(array $fila, int $almacenId): array
    {
        if (isset($fila['_fecha_B']) || isset($fila['_fecha_N'])) {
            throw new RuntimeException('Excel convirtió la cantidad o concentración en una fecha; revisar el valor original.');
        }
        foreach (['D' => 'nombre', 'F' => 'genérico', 'H' => 'familia', 'I' => 'laboratorio', 'M' => 'presentación', 'N' => 'concentración', 'O' => 'unidad'] as $columna => $campo) {
            if (trim($fila[$columna] ?? '') === '') {
                throw new RuntimeException('Falta '.$campo.'.');
            }
        }
        $componentes = $this->separar($fila['F']);
        if (count($componentes) === 1 && preg_match('/\pL\/\pL/u', $fila['F'])) {
            $componentes = preg_split('/(?<=\pL)\/(?=\pL)/u', $fila['F']);
        }
        $valores = $this->separar($fila['N']);
        $unidades = $this->separar($fila['O']);
        if (count($unidades) === 1 && preg_match('/^(?:MG|G|GR|UG|MCG|UI)(?:\/(?:MG|G|GR|UG|MCG|UI))+$/i', $unidades[0])) {
            $unidades = explode('/', $unidades[0]);
            $valores = count($valores) === 1 ? explode('/', $valores[0]) : $valores;
        }
        if (count($unidades) === 1) {
            $unidades = array_fill(0, count($componentes), $unidades[0]);
        }
        if (count($componentes) !== count($valores) || count($valores) !== count($unidades)) {
            throw new RuntimeException('No coinciden componentes, concentraciones y unidades.');
        }
        foreach ($valores as $valor) {
            if (! preg_match('/^\d+(?:[.,]\d+)?(?:\s*\/\s*\d+(?:[.,]\d+)?)?$/u', $valor)) {
                throw new RuntimeException('Concentración ambigua: '.$valor);
            }
        }
        $cantidades = $this->lineas($fila['B'] ?? '');
        $lotes = $this->lineas($fila['J'] ?? '');
        $vencimientos = $this->lineas($fila['K'] ?? '');
        if (count($lotes) === 1 && CamposOpcionalesMedicamento::lote($lotes[0]) === null) {
            $lotes = array_fill(0, count($cantidades), '');
        }
        if (count($vencimientos) === 1 && CamposOpcionalesMedicamento::vencimiento($vencimientos[0]) === null) {
            $vencimientos = array_fill(0, count($cantidades), '');
        }
        if (count($cantidades) !== count($lotes) || count($lotes) !== count($vencimientos)) {
            throw new RuntimeException('No coinciden las cantidades, los lotes y los vencimientos.');
        }
        $registros = [];
        foreach ($cantidades as $indice => $cantidad) {
            if (! ctype_digit($cantidad) || (int) $cantidad < 1) {
                throw new RuntimeException('Cantidad vacía, no positiva o ambigua.');
            }
            $vence = CamposOpcionalesMedicamento::vencimiento($vencimientos[$indice]);
            $registros[] = ['almacen' => $almacenId, 'cantidad' => (int) $cantidad, 'lote' => CamposOpcionalesMedicamento::lote($lotes[$indice]),
                'vence' => $vence === null ? null : $this->vencimiento($vence), 'venta1' => null, 'venta2' => null];
        }

        return [
            'nombre' => Str::squish($fila['D']), 'generico' => Str::squish($fila['F']),
            'laboratorio' => Str::squish($fila['I']), 'descripcion' => trim($fila['E'] ?? '') ?: null,
            'barras' => CamposOpcionalesMedicamento::barras($fila['R'] ?? null), 'presentacion_nombre' => Str::squish($fila['M']),
            'familia_nombre' => Str::squish($fila['H']),
            'componentes' => array_map(fn (string $nombre, int $indice): array => [
                'componente' => $nombre, 'valor' => $valores[$indice], 'unidad' => $unidades[$indice],
            ], $componentes, array_keys($componentes)),
            'lotes' => $registros,
        ];
    }

    /** @return list<string> */
    private function separar(string $valor): array
    {
        return array_map(fn (string $parte): string => Str::squish($parte), preg_split('/\s*[-+;\r\n]+\s*|\s{2,}/u', trim($valor)));
    }

    /** @return list<string> */
    private function lineas(string $valor): array
    {
        return array_map('trim', preg_split('/\r\n|\r|\n|\s*--+\s*/u', trim($valor)));
    }

    private function vencimiento(string $valor): string
    {
        if (is_numeric($valor) && (float) $valor >= 10000 && (float) $valor <= 100000) {
            return CarbonImmutable::create(1899, 12, 30)->addDays((int) $valor)->endOfMonth()->toDateString();
        }
        if (preg_match('/^(\d{1,2})\/(\d{2}|\d{4})$/', $valor, $partes)) {
            $mes = (int) $partes[1];
            $anio = (int) $partes[2];
            $anio += $anio < 100 ? 2000 : 0;
        } elseif (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $valor, $partes) && checkdate((int) $partes[2], (int) $partes[1], (int) $partes[3])) {
            $mes = (int) $partes[2];
            $anio = (int) $partes[3];
        } else {
            throw new RuntimeException('Vencimiento vacío o ambiguo: '.$valor);
        }
        if (! checkdate($mes, 1, $anio)) {
            throw new RuntimeException('Mes de vencimiento inválido: '.$valor);
        }

        return CarbonImmutable::create($anio, $mes, 1)->endOfMonth()->toDateString();
    }
}
