<?php

namespace App\Flows\Laboratorio;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class OperacionLaboratorio
{
    public function __construct(private FormulasLaboratorio $formulas) {}

    /** @return array<string, mixed> */
    public function catalogo(bool $bloquear = false): array
    {
        $q = DB::table('laboratorio_configuracion')->where('id', 1);
        $fila = ($bloquear ? $q->lockForUpdate() : $q)->first();

        return [...json_decode($fila->contenido, true, 512, JSON_THROW_ON_ERROR), 'revision' => (int) $fila->revision];
    }

    /** @param array<string, mixed> $datos @return array<string, mixed> */
    public function validarCatalogo(array $datos): array
    {
        $p = 'tipos.*.parametros.*';
        $reglas = [
            'categorias' => 'present|array|max:500', 'categorias.*' => 'array:id,nombre,descripcion,activa',
            'categorias.*.id' => 'required|string|max:100|distinct', 'categorias.*.nombre' => 'required|string|max:180',
            'categorias.*.descripcion' => 'present|nullable|string|max:3000', 'categorias.*.activa' => 'required|boolean',
            'tipos' => 'present|array|max:2000', 'tipos.*' => 'array:id,inventarioId,codigo,nombre,categoriaId,tipoMuestra,descripcion,activo,mostrarNotas,mostrarMetodologia,notas,metodologia,parametros',
            'tipos.*.id' => 'required|string|max:100|distinct', 'tipos.*.inventarioId' => 'sometimes|nullable|string|max:100',
            'tipos.*.codigo' => 'required|string|max:100', 'tipos.*.nombre' => 'required|string|max:180',
            'tipos.*.categoriaId' => 'present|nullable|string|max:100', 'tipos.*.tipoMuestra' => 'present|nullable|string|max:120',
            'tipos.*.descripcion' => 'present|nullable|string|max:3000', 'tipos.*.activo' => 'required|boolean',
            'tipos.*.mostrarNotas' => 'sometimes|boolean', 'tipos.*.mostrarMetodologia' => 'sometimes|boolean',
            'tipos.*.notas' => 'sometimes|nullable|string|max:2000', 'tipos.*.metodologia' => 'sometimes|nullable|string|max:2000',
            'tipos.*.parametros' => 'required|array|min:1|max:200',
            $p => 'array:id,nombre,categoria,tipo,unidad,referencia,notaReferencia,rangoReferencia,formula',
            "$p.id" => 'required|string|max:100', "$p.nombre" => 'required|string|max:180',
            "$p.categoria" => 'sometimes|nullable|string|max:180', "$p.tipo" => 'required|in:numero,texto',
            "$p.unidad" => 'present|nullable|string|max:80', "$p.referencia" => 'present|nullable|string|max:3000',
            "$p.notaReferencia" => 'sometimes|nullable|string|max:2000',
            ...$this->reglasCalculo($p),
        ];
        $d = Validator::make($datos, $reglas)->validate();
        foreach ($d['categorias'] as &$categoria) {
            $categoria['nombre'] = trim($categoria['nombre']);
            $categoria['descripcion'] = trim($categoria['descripcion'] ?? '');
        } unset($categoria);
        foreach (['categorias' => 'nombre', 'tipos' => 'codigo'] as $coleccion => $campo) {
            $valores = array_map(fn (array $v): string => mb_strtolower(trim($v[$campo])), $d[$coleccion]);
            $this->formulas->exigir(count($valores) === count(array_unique($valores)), 'No se permiten nombres o códigos repetidos.');
        }
        $nombres = array_map(fn (array $v): string => mb_strtolower(trim($v['nombre'])), $d['tipos']);
        $this->formulas->exigir(count($nombres) === count(array_unique($nombres)), 'No se permiten exámenes con el mismo nombre.');
        $parametros = [];
        foreach ($d['tipos'] as &$tipo) {
            foreach (['codigo', 'nombre', 'categoriaId', 'tipoMuestra', 'descripcion'] as $campo) {
                $tipo[$campo] = trim($tipo[$campo] ?? '');
            }
            $tipo['codigo'] = mb_strtoupper($tipo['codigo']);
            $this->formulas->exigir(! $tipo['categoriaId'] || in_array($tipo['categoriaId'], array_column($d['categorias'], 'id'), true), 'La categoría del examen no existe.');
            $ids = array_column($tipo['parametros'], 'id');
            $this->formulas->exigir(count($ids) === count(array_unique($ids)), 'Los identificadores de parámetros deben ser únicos dentro del examen.');
            $nombres = array_map(fn (array $v): string => mb_strtolower(trim($v['nombre'])), $tipo['parametros']);
            $this->formulas->exigir(count($nombres) === count(array_unique($nombres)), 'No repitas el nombre de un parámetro dentro del examen.');
            foreach ($tipo['parametros'] as &$parametro) {
                foreach (['nombre', 'unidad', 'referencia'] as $campo) {
                    $parametro[$campo] = trim($parametro[$campo] ?? '');
                }
                $this->validarRango($parametro);
                if (isset($parametro['formula'])) {
                    foreach ($parametro['formula']['fuentes'] as &$fuente) {
                        $fuente['unidad'] ??= '';
                    } unset($fuente);
                    $this->formulas->exigir($parametro['tipo'] === 'numero', 'Solo los parámetros numéricos admiten fórmulas.');
                    $this->formulas->validar($parametro['formula']);
                }
                $parametros[json_encode([$tipo['id'], $parametro['id']], JSON_THROW_ON_ERROR)] = $parametro;
            }
            unset($parametro);
        }
        unset($tipo);
        $visitando = [];
        $listos = [];
        $revisar = function (string $clave) use (&$revisar, &$visitando, &$listos, $parametros): void {
            if (isset($listos[$clave])) {
                return;
            }
            $this->formulas->exigir(! isset($visitando[$clave]), 'Las fórmulas tienen una dependencia circular.');
            $p = $parametros[$clave] ?? null;
            $this->formulas->exigir($p !== null && $p['tipo'] === 'numero', 'Las fórmulas requieren parámetros numéricos existentes.');
            $visitando[$clave] = true;
            foreach ($p['formula']['fuentes'] ?? [] as $f) {
                $origen = json_encode([$f['estudioId'], $f['parametroId']], JSON_THROW_ON_ERROR);
                $this->formulas->exigir(isset($parametros[$origen]) && $parametros[$origen]['unidad'] === $f['unidad'], 'Revisa los orígenes y unidades de la fórmula.');
                $revisar($origen);
            }
            unset($visitando[$clave]);
            $listos[$clave] = true;
        };
        foreach ($parametros as $clave => $p) {
            if (isset($p['formula'])) {
                $revisar($clave);
            }
        }

        return $d;
    }

    /** @return array<string, string> */
    public function reglasCalculo(string $p): array
    {
        return [
            "$p.rangoReferencia" => 'sometimes|nullable|array:minimo,maximo,minimoInclusivo,maximoInclusivo',
            "$p.rangoReferencia.minimo" => 'nullable|numeric', "$p.rangoReferencia.maximo" => 'nullable|numeric',
            "$p.rangoReferencia.minimoInclusivo" => 'sometimes|boolean', "$p.rangoReferencia.maximoInclusivo" => 'sometimes|boolean',
            "$p.formula" => 'sometimes|nullable|array:expresion,fuentes,decimales,limite',
            "$p.formula.expresion" => 'required_with:'.$p.'.formula|string|max:300',
            "$p.formula.decimales" => 'required_with:'.$p.'.formula|integer|min:0|max:8',
            "$p.formula.fuentes" => 'present_with:'.$p.'.formula|array|max:50',
            "$p.formula.fuentes.*" => 'array:variable,estudioId,parametroId,unidad',
            "$p.formula.fuentes.*.variable" => 'required|string|regex:/^[A-Z][A-Z0-9]*$/|max:40',
            "$p.formula.fuentes.*.estudioId" => 'required|string|max:100', "$p.formula.fuentes.*.parametroId" => 'required|string|max:100',
            "$p.formula.fuentes.*.unidad" => 'present|nullable|string|max:80',
            "$p.formula.limite" => 'sometimes|nullable|array:variable,maximoExclusivo',
            "$p.formula.limite.variable" => 'required_with:'.$p.'.formula.limite|string|max:40',
            "$p.formula.limite.maximoExclusivo" => 'required_with:'.$p.'.formula.limite|numeric',
        ];
    }

    /** @param array<string, mixed> $p */
    private function validarRango(array $p): void
    {
        $r = $p['rangoReferencia'] ?? null;
        if ($r === null) {
            return;
        }
        $min = $r['minimo'] ?? null;
        $max = $r['maximo'] ?? null;
        $this->formulas->exigir(($p['tipo'] ?? 'numero') === 'numero' && ($min !== null || $max !== null)
            && ($min === null || $max === null || $min < $max || ($min == $max && ($r['minimoInclusivo'] ?? true) && ($r['maximoInclusivo'] ?? true))), 'Revisa los límites del valor de referencia.');
    }

    /** @param array<string, mixed> $datos @return array<string, mixed> */
    public function crear(array $datos, string $responsable): array
    {
        $d = Validator::make($datos, [
            'id' => 'required|uuid', 'paciente' => 'required|string|max:250', 'ci' => 'required|string|max:80',
            'pacienteId' => 'sometimes|nullable|uuid', 'profesionalId' => 'sometimes|nullable|uuid',
            'medico' => 'present|nullable|string|max:250', 'consultaId' => 'required|string|max:180',
            'origen' => 'required|in:ambulatorio,internacion', 'procedencia' => 'sometimes|in:recepcion,consultorio',
            'indicaciones' => 'sometimes|nullable|string|max:3000', 'prioridad' => 'sometimes|in:normal,urgente',
            'estudios' => 'required|array|min:1|max:100', 'estudios.*' => 'array:id,nombre',
            'estudios.*.id' => 'required|string|max:100|distinct', 'estudios.*.nombre' => 'required|string|max:180',
        ])->validate();

        return DB::transaction(function () use ($d, $responsable): array {
            $catalogo = $this->catalogo(true);
            $d['estudios'] = array_map(function (array $e) use ($catalogo): array {
                $tipo = collect($catalogo['tipos'])->first(fn (array $t): bool => $t['id'] === $e['id'] || ($t['inventarioId'] ?? null) === $e['id']);

                return ['id' => $tipo['id'] ?? $e['id'], 'nombre' => $tipo['nombre'] ?? $e['nombre']];
            }, $d['estudios']);
            $this->formulas->exigir(count(array_unique(array_column($d['estudios'], 'id'))) === count($d['estudios']), 'No repitas el mismo examen en la orden.');
            $previa = DB::table('laboratorio_solicitudes')->where('id', $d['id'])->first();
            if ($previa) {
                $anterior = $this->leerFila($previa);
                abort_unless($anterior['ci'] === $d['ci'] && $anterior['consultaId'] === $d['consultaId'] && $anterior['origen'] === $d['origen'] && array_column($anterior['estudios'], 'id') === array_column($d['estudios'], 'id'), 409, 'El identificador ya corresponde a otra orden.');

                return $anterior;
            }
            $pendientes = DB::table('laboratorio_solicitudes')->where('consulta_id', $d['consultaId'])->where('origen', $d['origen'])->whereIn('estado', ['pendiente', 'en_proceso'])->get();
            $usados = [];
            foreach ($pendientes as $fila) {
                $anterior = $this->leerFila($fila);
                if ($anterior['ci'] === $d['ci'] && array_column($anterior['estudios'], 'id') === array_column($d['estudios'], 'id')) {
                    return $anterior;
                }
                $usados = [...$usados, ...array_column($anterior['estudios'], 'id')];
            }
            $estudios = [];
            foreach ($d['estudios'] as $e) {
                $this->formulas->exigir(! in_array($e['id'], $usados, true), 'Estos estudios ya están pendientes para esta consulta.');
                $tipo = collect($catalogo['tipos'])->firstWhere('id', $e['id']);
                $estudios[] = $this->prepararEstudio($e, $tipo, $catalogo);
            }
            $fecha = now()->toISOString();
            $solicitud = [...$d, 'medico' => $d['medico'] ?? '', 'estudios' => $estudios, 'fecha' => $fecha, 'actualizadoEn' => $fecha, 'estado' => 'pendiente', 'observacion' => '', 'solicitadoPor' => $responsable];
            DB::table('laboratorio_solicitudes')->insert(['id' => $d['id'], 'ci' => $d['ci'], 'consulta_id' => $d['consultaId'], 'origen' => $d['origen'], 'estado' => 'pendiente', 'contenido' => json_encode($solicitud, JSON_THROW_ON_ERROR), 'revision' => 1, 'created_at' => now(), 'updated_at' => now()]);

            return [...$solicitud, 'revision' => 1];
        });
    }

    /**
     * @param  array<string, mixed>  $e
     * @param  array<string, mixed>|null  $tipo
     * @param  array<string, mixed>  $catalogo
     * @return array<string, mixed>
     */
    private function prepararEstudio(array $e, ?array $tipo, array $catalogo): array
    {
        if ($tipo) {
            $categoria = collect($catalogo['categorias'])->firstWhere('id', $tipo['categoriaId']);
            $this->formulas->exigir($tipo['activo'] && ($categoria['activa'] ?? true), 'Uno de los estudios fue desactivado.');
        }
        $parametros = $tipo['parametros'] ?? [];

        return [...($tipo === null ? ['sinConfigurar' => true] : []), 'id' => $e['id'], 'nombre' => $tipo['nombre'] ?? $e['nombre'], 'tipoMuestra' => $tipo['tipoMuestra'] ?? '',
            'mostrarNotas' => $tipo['mostrarNotas'] ?? ! empty($tipo['notas']), 'mostrarMetodologia' => $tipo['mostrarMetodologia'] ?? ! empty($tipo['metodologia']),
            ...(($tipo['mostrarNotas'] ?? ! empty($tipo['notas'])) && isset($tipo['notas']) ? ['notas' => trim($tipo['notas'])] : []),
            ...(($tipo['mostrarMetodologia'] ?? ! empty($tipo['metodologia'])) && isset($tipo['metodologia']) ? ['metodologia' => trim($tipo['metodologia'])] : []),
            'resultados' => array_map(fn (array $p): array => [...collect($p)->except(['id', 'nombre', 'categoria'])->all(), 'id' => (string) Str::uuid(), 'parametroId' => $p['id'], 'parametro' => $p['nombre'], 'valor' => ''], $parametros)];
    }

    /** @return array<string, mixed> */
    public function leerFila(object $fila): array
    {
        return [...json_decode($fila->contenido, true, 512, JSON_THROW_ON_ERROR), 'revision' => (int) $fila->revision];
    }

    /** @param array<string, mixed> $datos @return array{catalogo: int, solicitudes: int} */
    public function importar(array $datos, string $responsable): array
    {
        $catalogo = $this->validarCatalogo($datos['catalogo'] ?? []);
        $d = Validator::make($datos, ['solicitudes' => 'present|array|max:2000', 'solicitudes.*' => 'array'])->validate();
        $solicitudes = [];
        foreach ($d['solicitudes'] as $s) {
            if (is_array($s['estudios'] ?? null)) {
                $s['estudios'] = array_map(fn (mixed $estudio): mixed => is_array($estudio)
                    ? collect($estudio)->except(['codigo', 'tipo', 'unidad', 'precio', 'categoria', 'grupo', 'tipoServicio', 'fechaVencimiento', 'modalidadCobro', 'inventarioId', 'categoriaId', 'descripcion', 'activo', 'parametros'])->all()
                    : $estudio, $s['estudios']);
            }
            $p = 'estudios.*.resultados.*';
            $v = Validator::make($s, [
                'id' => 'required|uuid', 'pacienteId' => 'sometimes|nullable|uuid', 'profesionalId' => 'sometimes|nullable|uuid',
                'paciente' => 'required|string|max:250', 'ci' => 'required|string|max:80', 'medico' => 'present|nullable|string|max:250',
                'consultaId' => 'required|string|max:180', 'origen' => 'required|in:ambulatorio,internacion', 'estado' => 'required|in:pendiente,en_proceso,completado,anulado',
                'fecha' => 'required|date', 'actualizadoEn' => 'required|date', 'finalizadoEn' => 'sometimes|nullable|date',
                'fechaResultado' => 'sometimes|nullable|date_format:Y-m-d', 'observacion' => 'present|nullable|string|max:3000',
                'registradoPor' => 'sometimes|nullable|string|max:250', 'solicitadoPor' => 'sometimes|nullable|string|max:250',
                'procedencia' => 'sometimes|in:recepcion,consultorio', 'prioridad' => 'sometimes|in:normal,urgente', 'indicaciones' => 'sometimes|nullable|string|max:3000',
                'tomaMuestra.id' => 'sometimes|uuid',
                'tomaMuestra' => 'sometimes|nullable|array:id,tomadaEn,registradaEn,registradoPor,observaciones,muestras',
                'tomaMuestra.tomadaEn' => 'required_with:tomaMuestra|date', 'tomaMuestra.registradaEn' => 'required_with:tomaMuestra|date',
                'tomaMuestra.registradoPor' => 'required_with:tomaMuestra|string|max:250', 'tomaMuestra.observaciones' => 'present_with:tomaMuestra|nullable|string|max:2000',
                'tomaMuestra.muestras' => 'required_with:tomaMuestra|array|min:1|max:100', 'tomaMuestra.muestras.*' => 'array:estudioId,tipoMuestra',
                'tomaMuestra.muestras.*.estudioId' => 'required|string|max:100|distinct', 'tomaMuestra.muestras.*.tipoMuestra' => 'required|string|max:120',
                'estudios' => 'required|array|min:1|max:100', 'estudios.*' => 'array:id,nombre,tipoMuestra,mostrarNotas,mostrarMetodologia,notas,metodologia,resultados',
                'estudios.*.id' => 'required|string|max:100|distinct', 'estudios.*.nombre' => 'required|string|max:180',
                'estudios.*.tipoMuestra' => 'sometimes|nullable|string|max:120', 'estudios.*.mostrarNotas' => 'sometimes|boolean', 'estudios.*.mostrarMetodologia' => 'sometimes|boolean',
                'estudios.*.notas' => 'sometimes|nullable|string|max:2000', 'estudios.*.metodologia' => 'sometimes|nullable|string|max:2000',
                'estudios.*.resultados' => 'required|array|min:1|max:200',
                $p => 'array:id,parametroId,parametro,valor,unidad,referencia,notaReferencia,rangoReferencia,tipo,formula,observacion,registradoEn,adjuntos',
                "$p.id" => 'required|string|max:100', "$p.parametroId" => 'sometimes|nullable|string|max:100', "$p.parametro" => 'required|string|max:180',
                "$p.valor" => 'present|nullable|string|max:3000', "$p.unidad" => 'present|nullable|string|max:80', "$p.referencia" => 'present|nullable|string|max:3000',
                "$p.tipo" => 'sometimes|in:numero,texto', "$p.notaReferencia" => 'sometimes|nullable|string|max:2000', "$p.observacion" => 'sometimes|nullable|string|max:3000',
                "$p.registradoEn" => 'sometimes|nullable|date', "$p.adjuntos" => 'sometimes|array|max:10', "$p.adjuntos.*" => 'array:id,nombre,tipo,contenido',
                "$p.adjuntos.*.id" => 'required|string|max:100', "$p.adjuntos.*.nombre" => 'required|string|max:250', "$p.adjuntos.*.tipo" => 'required|string|max:100', "$p.adjuntos.*.contenido" => 'required|string|max:1000000',
                ...$this->reglasCalculo($p),
            ], [
                'estudios.array' => 'La lista de estudios de la orden tiene un formato incompatible.',
                'estudios.*.array' => 'Un estudio tiene un formato incompatible o campos no reconocidos. No se importaron los registros.',
            ])->validate();
            foreach (['medico', 'observacion'] as $campo) {
                $v[$campo] ??= '';
            }
            foreach ($v['estudios'] as &$e) {
                foreach ($e['resultados'] as &$r) {
                    foreach (['valor', 'unidad', 'referencia'] as $campo) {
                        $r[$campo] ??= '';
                    }
                    $this->validarRango($r);
                    if (isset($r['formula'])) {
                        foreach ($r['formula']['fuentes'] as &$f) {
                            $f['unidad'] ??= '';
                        } unset($f);
                        $this->formulas->validar($r['formula']);
                    }
                } unset($r);
            } unset($e);
            $solicitudes[] = $v;
        }

        return DB::transaction(function () use ($catalogo, $solicitudes, $responsable): array {
            $actual = $this->catalogo(true);
            $nuevos = 0;
            foreach (['tipos', 'categorias'] as $grupo) {
                foreach ($catalogo[$grupo] as $item) {
                    $existente = collect($actual[$grupo])->firstWhere('id', $item['id']);
                    if ($existente) {
                        abort_unless($existente == $item, 409, 'Hay configuraciones con el mismo identificador y datos distintos. No se sobrescribió el servidor.');

                        continue;
                    }
                    $actual[$grupo][] = $item;
                    $nuevos++;
                }
            }
            $validado = $this->validarCatalogo($actual);
            if ($nuevos) {
                DB::table('laboratorio_configuracion')->where('id', 1)->update(['contenido' => json_encode($validado, JSON_THROW_ON_ERROR), 'revision' => $actual['revision'] + 1, 'updated_at' => now()]);
            }
            $insertadas = 0;
            foreach ($solicitudes as $s) {
                $fila = DB::table('laboratorio_solicitudes')->where('id', $s['id'])->first();
                if ($fila) {
                    $guardada = $this->leerFila($fila);
                    $comparacion = collect($guardada)->except(['revision', 'importadoPor', 'importadoEn'])->all();
                    abort_unless($comparacion == $s, 409, 'Una orden local difiere de la registrada. No se sobrescribieron datos.');

                    continue;
                }
                $s['importadoPor'] = $responsable;
                $s['importadoEn'] = now()->toISOString();
                DB::table('laboratorio_solicitudes')->insert(['id' => $s['id'], 'ci' => $s['ci'], 'consulta_id' => $s['consultaId'], 'origen' => $s['origen'], 'estado' => $s['estado'], 'revision' => 1, 'contenido' => json_encode($s, JSON_THROW_ON_ERROR), 'created_at' => CarbonImmutable::parse($s['fecha']), 'updated_at' => now()]);
                $insertadas++;
            }

            return ['catalogo' => $nuevos, 'solicitudes' => $insertadas];
        });
    }

    /** @param array<string, mixed> $datos @return array<string, mixed> */
    public function modificar(string $id, array $datos, string $responsable, bool $muestra): array
    {
        $reglas = ['revision' => 'required|integer|min:1'];
        if ($muestra) {
            $reglas += ['tomadaEn' => 'required|date', 'observaciones' => 'present|nullable|string|max:2000',
                'muestras' => 'required|array|min:1|max:100', 'muestras.*' => 'array:estudioId,tipoMuestra',
                'muestras.*.estudioId' => 'required|string|max:100|distinct', 'muestras.*.tipoMuestra' => 'required|string|max:120'];
        } else {
            $reglas += ['fechaResultado' => 'required|date_format:Y-m-d', 'finalizar' => 'required|boolean', 'observacion' => 'present|nullable|string|max:3000',
                'estudios' => 'required|array|min:1|max:100', 'estudios.*' => 'array:id,notas,metodologia,resultados',
                'estudios.*.id' => 'required|string|max:100|distinct', 'estudios.*.notas' => 'sometimes|nullable|string|max:2000',
                'estudios.*.metodologia' => 'sometimes|nullable|string|max:2000', 'estudios.*.resultados' => 'required|array|min:1|max:200',
                'estudios.*.resultados.*' => 'array:id,valor', 'estudios.*.resultados.*.id' => 'required|string|max:100',
                'estudios.*.resultados.*.valor' => 'present|nullable|string|max:3000'];
        }
        $d = Validator::make($datos, $reglas)->validate();

        return DB::transaction(function () use ($id, $d, $responsable, $muestra): array {
            $fila = DB::table('laboratorio_solicitudes')->where('id', $id)->lockForUpdate()->first();
            abort_unless($fila, 404);
            $s = $this->leerFila($fila);
            abort_unless($s['revision'] === $d['revision'], 409, 'La orden cambió en otra PC. Vuelve a abrirla antes de guardar.');
            $this->formulas->exigir(! in_array($s['estado'], ['completado', 'anulado'], true), 'La orden es de solo lectura.');
            $fecha = now()->toISOString();
            if ($muestra) {
                $this->formulas->exigir(! isset($s['tomaMuestra']), 'La toma de muestra ya fue registrada.');
                $tomada = CarbonImmutable::parse($d['tomadaEn']);
                $this->formulas->exigir($tomada->lessThanOrEqualTo(now()->addMinute()), 'La toma de muestra no puede tener una fecha futura.');
                $ids = array_column($d['muestras'], 'estudioId');
                $esperados = array_column($s['estudios'], 'id');
                $this->formulas->exigir(count($ids) === count($esperados) && ! array_diff($esperados, $ids), 'Registra una muestra para cada estudio.');
                $catalogo = null;
                foreach ($s['estudios'] as $indice => $estudio) {
                    if (empty($estudio['sinConfigurar'])) {
                        continue;
                    }
                    $catalogo ??= $this->catalogo();
                    $tipos = collect($catalogo['tipos']);
                    $tipo = $tipos->firstWhere('id', $estudio['id']) ?? $tipos->firstWhere('inventarioId', $estudio['id']);
                    if (! $tipo) {
                        $coincidencias = $tipos->filter(fn (array $t): bool => mb_strtolower($t['nombre']) === mb_strtolower($estudio['nombre']));
                        $tipo = $coincidencias->count() === 1 ? $coincidencias->first() : null;
                    }
                    $this->formulas->exigir($tipo !== null, 'Configura el examen '.$estudio['nombre'].' antes de procesar la muestra.');
                    $s['estudios'][$indice] = $this->prepararEstudio($estudio, $tipo, $catalogo);
                    $s['estudios'][$indice]['id'] = $tipo['id'];
                    foreach ($d['muestras'] as &$item) {
                        if ($item['estudioId'] === $estudio['id']) {
                            $item['estudioId'] = $tipo['id'];
                        }
                    }
                    unset($item);
                }
                $this->formulas->exigir(count(array_unique(array_column($s['estudios'], 'id'))) === count($s['estudios']), 'Revisa los estudios duplicados antes de procesar la muestra.');
                $s['tomaMuestra'] = ['id' => (string) Str::uuid(), 'tomadaEn' => $tomada->toISOString(), 'registradaEn' => $fecha, 'registradoPor' => $responsable, 'observaciones' => trim($d['observaciones'] ?? ''), 'muestras' => $d['muestras']];
            } else {
                $this->formulas->exigir(isset($s['tomaMuestra']), 'Registra primero la toma de muestra antes de cargar resultados.');
                $diaToma = CarbonImmutable::parse($s['tomaMuestra']['tomadaEn'])->setTimezone('America/La_Paz')->toDateString();
                $this->formulas->exigir($d['fechaResultado'] >= $diaToma && $d['fechaResultado'] <= now('America/La_Paz')->toDateString(), 'La fecha del resultado debe ser posterior o igual a la toma y no futura.');
                $this->formulas->exigir(count($d['estudios']) === count($s['estudios']), 'Los estudios de la orden no coinciden.');
                foreach ($s['estudios'] as &$estudio) {
                    $entrada = collect($d['estudios'])->firstWhere('id', $estudio['id']);
                    $this->formulas->exigir($entrada !== null && count($entrada['resultados']) === count($estudio['resultados']) && count(array_unique(array_column($entrada['resultados'], 'id'))) === count($entrada['resultados']), 'Los parámetros de la orden no coinciden.');
                    foreach (['notas', 'metodologia'] as $campo) {
                        $estudio[$campo] = trim($entrada[$campo] ?? '');
                    }
                    foreach ($estudio['resultados'] as &$r) {
                        $valor = collect($entrada['resultados'])->firstWhere('id', $r['id']);
                        $this->formulas->exigir($valor !== null, 'No puedes quitar parámetros del estudio.');
                        $r['valor'] = trim($valor['valor'] ?? '');
                        if ($r['valor'] !== '') {
                            $r['registradoEn'] = $fecha;
                        }
                    }
                    unset($r);
                }
                unset($estudio);
                $s['estudios'] = $this->formulas->calcular($s['estudios'], $d['finalizar']);
                if ($d['finalizar']) {
                    foreach ($s['estudios'] as $e) {
                        foreach ($e['resultados'] as $r) {
                            $this->formulas->exigir(trim($r['valor']) !== '', 'Completa todos los resultados antes de finalizar.');
                            if (($r['tipo'] ?? '') === 'numero') {
                                $v = str_replace(',', '.', $r['valor']);
                                $this->formulas->exigir(preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/', $v) === 1 && is_finite((float) $v), 'Ingresa un resultado numérico válido.');
                            }
                        }
                    }
                    $s['finalizadoEn'] = $fecha;
                }
                $s['fechaResultado'] = $d['fechaResultado'];
                $s['observacion'] = trim($d['observacion'] ?? '');
                $s['registradoPor'] = $responsable;
            }
            $s['estado'] = (! $muestra && $d['finalizar']) ? 'completado' : 'en_proceso';
            $s['actualizadoEn'] = $fecha;
            $s['revision']++;
            DB::table('laboratorio_solicitudes')->where('id', $id)->update(['contenido' => json_encode($s, JSON_THROW_ON_ERROR), 'estado' => $s['estado'], 'revision' => $s['revision'], 'updated_at' => now()]);

            unset($s['versionesAnteriores']);

            return $s;
        });
    }
}
