<?php

namespace App\Flows\Laboratorio;

use Illuminate\Validation\ValidationException;

class FormulasLaboratorio
{
    /** @param array<string, float|int> $valores @return array{valor: float, variables: list<string>} */
    public function evaluar(string $expresion, array $valores = [], bool $validando = false): array
    {
        $this->exigir(trim($expresion) !== '' && mb_strlen($expresion) <= 300, 'Escribe una fórmula de hasta 300 caracteres.');
        preg_match_all('/(?:\d+(?:\.\d*)?|\.\d+)|[A-Z][A-Z0-9]*|[()+*\/\-]|\S/u', $expresion, $coincidencias);
        $tokens = $coincidencias[0];
        $indice = 0;
        $variables = [];
        $suma = null;
        $factor = function () use (&$factor, &$suma, &$indice, $tokens, &$variables, $valores): float {
            $token = $tokens[$indice++] ?? '';
            if ($token === '+' || $token === '-') {
                return ($token === '-' ? -1 : 1) * $factor();
            }
            if ($token === '(') {
                $valor = $suma();
                $this->exigir(($tokens[$indice++] ?? '') === ')', 'Revisa los paréntesis de la fórmula.');

                return $valor;
            }
            if (preg_match('/^(?:\d+(?:\.\d*)?|\.\d+)$/', $token)) {
                return (float) $token;
            }
            if (preg_match('/^[A-Z][A-Z0-9]*$/', $token)) {
                $variables[$token] = true;

                return (float) ($valores[$token] ?? 1);
            }
            $this->exigir(false, 'Usa números, variables, +, -, *, / y paréntesis.');

            return 0;
        };
        $producto = function () use ($factor, &$indice, $tokens, $validando): float {
            $valor = $factor();
            while (in_array($tokens[$indice] ?? '', ['*', '/'], true)) {
                $op = $tokens[$indice++];
                $siguiente = $factor();
                if ($validando && $siguiente == 0) {
                    $siguiente = 1;
                }
                $this->exigir($op !== '/' || $siguiente != 0, 'Cálculo inválido o división por cero.');
                $valor = $op === '*' ? $valor * $siguiente : $valor / $siguiente;
            }

            return $valor;
        };
        $suma = function () use ($producto, &$indice, $tokens): float {
            $valor = $producto();
            while (in_array($tokens[$indice] ?? '', ['+', '-'], true)) {
                $op = $tokens[$indice++];
                $siguiente = $producto();
                $valor = $op === '+' ? $valor + $siguiente : $valor - $siguiente;
            }

            return $valor;
        };
        $valor = $suma();
        $this->exigir($indice === count($tokens) && is_finite($valor), 'La fórmula contiene términos inválidos.');

        return ['valor' => $valor, 'variables' => array_keys($variables)];
    }

    /** @param array<string, mixed> $formula */
    public function validar(array $formula): void
    {
        $variables = $this->evaluar($formula['expresion'], [], true)['variables'];
        $fuentes = array_column($formula['fuentes'], 'variable');
        $this->exigir(count($fuentes) === count($variables) && count(array_unique($fuentes)) === count($variables) && ! array_diff($variables, $fuentes), 'Asigna un origen a cada variable de la fórmula.');
        if (isset($formula['limite'])) {
            $this->exigir(in_array($formula['limite']['variable'], $variables, true), 'Revisa la variable del límite de cálculo.');
        }
    }

    /** @param list<array<string, mixed>> $estudios @return list<array<string, mixed>> */
    public function calcular(array $estudios, bool $finalizar): array
    {
        $visitando = [];
        $listos = [];
        $errores = [];
        $calcular = function (int $ei, int $ri) use (&$calcular, &$estudios, &$visitando, &$listos, &$errores): float {
            $clave = $ei.':'.$ri;
            $r = &$estudios[$ei]['resultados'][$ri];
            $this->exigir(! isset($visitando[$clave]), 'Dependencia circular en las fórmulas.');
            if (isset($errores[$clave])) {
                $this->exigir(false, 'Faltan datos de origen para la fórmula.');
            }
            if (isset($r['formula']) && ! isset($listos[$clave])) {
                $r['valor'] = '';
                $visitando[$clave] = true;
                try {
                    $formula = $r['formula'];
                    $valores = [];
                    foreach ($formula['fuentes'] as $fuente) {
                        $encontrado = false;
                        foreach ($estudios as $i => $estudio) {
                            if ($estudio['id'] !== $fuente['estudioId']) {
                                continue;
                            }
                            foreach ($estudio['resultados'] as $j => $origen) {
                                if (($origen['parametroId'] ?? '') !== $fuente['parametroId']) {
                                    continue;
                                }
                                $this->exigir(($origen['tipo'] ?? 'numero') === 'numero' && $origen['unidad'] === $fuente['unidad'], 'Revisa la unidad y el tipo del origen de la fórmula.');
                                $valores[$fuente['variable']] = $calcular($i, $j);
                                $encontrado = true;
                            }
                        }
                        $this->exigir($encontrado, 'Falta un estudio o parámetro de origen en esta orden.');
                    }
                    if (isset($formula['limite'])) {
                        $this->exigir($valores[$formula['limite']['variable']] < $formula['limite']['maximoExclusivo'], 'Resultado fuera del límite de cálculo.');
                    }
                    $r['valor'] = number_format($this->evaluar($formula['expresion'], $valores)['valor'], $formula['decimales'], '.', '');
                } catch (ValidationException $error) {
                    $errores[$clave] = true;
                    throw $error;
                } finally {
                    unset($visitando[$clave]);
                    $listos[$clave] = true;
                }
            }
            $texto = str_replace(',', '.', trim($r['valor']));
            $this->exigir(preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/', $texto) === 1 && is_finite((float) $texto), 'Completa un resultado numérico válido.');

            return (float) $texto;
        };
        foreach ($estudios as $ei => $estudio) {
            foreach ($estudio['resultados'] as $ri => $r) {
                if (! isset($r['formula'])) {
                    continue;
                }
                try {
                    $calcular($ei, $ri);
                } catch (ValidationException $error) {
                    if ($finalizar) {
                        throw $error;
                    }
                }
            }
        }

        return $estudios;
    }

    public function exigir(bool $valido, string $mensaje): void
    {
        if (! $valido) {
            throw ValidationException::withMessages(['laboratorio' => $mensaje]);
        }
    }
}
