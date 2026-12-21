<?php

namespace App\Flows\Farmacia;

use Illuminate\Support\Str;

class CamposOpcionalesMedicamento
{
    public static function barras(mixed $valor): mixed
    {
        return self::normalizar($valor, ['S/N', 'S/C', 'SIN CODIGO', 'SIN CODIGO DE BARRAS']);
    }

    public static function lote(mixed $valor): mixed
    {
        return self::normalizar($valor, ['S/L', 'S/N', 'SIN LOTE']);
    }

    public static function vencimiento(mixed $valor): mixed
    {
        return self::normalizar($valor, ['S/F', 'S/V', 'SIN FECHA', 'SIN VENCIMIENTO', '/']);
    }

    /** @param list<string> $marcadores */
    private static function normalizar(mixed $valor, array $marcadores): mixed
    {
        if (! is_string($valor)) {
            return $valor;
        }
        $valor = trim($valor);

        return $valor === '' || in_array(Str::upper(Str::ascii($valor)), $marcadores, true) ? null : $valor;
    }
}
