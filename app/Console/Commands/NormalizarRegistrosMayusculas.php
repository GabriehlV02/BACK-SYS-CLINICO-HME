<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

#[Signature('datos:mayusculas {--aplicar : Corrige registros e instala reglas para futuras escrituras} {--connection= : Conexion PostgreSQL}')]
#[Description('Normaliza campos de negocio sin alterar datos tecnicos')]
class NormalizarRegistrosMayusculas extends Command
{
    public function handle(): int
    {
        $db = DB::connection($this->option('connection') ?: null);
        if ($db->getDriverName() !== 'pgsql') {
            $this->error('La normalizacion requiere PostgreSQL.');

            return self::FAILURE;
        }
        $aplicar = (bool) $this->option('aplicar');
        $esquema = $this->identificador($db->scalar('select current_schema()'));
        $resultados = [];
        $db->beginTransaction();
        try {
            $db->statement("SET LOCAL lock_timeout = '5s'");
            $db->statement("SET LOCAL statement_timeout = '120s'");
            $this->crearFunciones($db, $esquema);
            $textos = config('mayusculas.textos', []);
            $json = config('mayusculas.json', []);
            foreach (array_unique([...array_keys($textos), ...array_keys($json)]) as $tabla) {
                $columnas = collect($db->getSchemaBuilder()->getColumns($tabla))->keyBy('name');
                $asignaciones = [];
                $condiciones = [];
                $camposNuevos = [];
                foreach (array_unique([...($textos[$tabla] ?? []), ...($json[$tabla] ?? [])]) as $campo) {
                    if (! $columnas->has($campo)) {
                        throw new InvalidArgumentException('Falta una columna configurada en '.$tabla.'.'.$campo);
                    }
                    $columna = $this->identificador($campo);
                    $esJson = in_array($campo, $json[$tabla] ?? [], true);
                    $tipo = $columnas[$campo]['type_name'];
                    if ($esJson && ! in_array($tipo, ['json', 'jsonb'], true)) {
                        throw new InvalidArgumentException('Se esperaba JSON en '.$tabla.'.'.$campo);
                    }
                    if (! $esJson && ! in_array($tipo, ['text', 'varchar', 'bpchar'], true)) {
                        throw new InvalidArgumentException('Se esperaba texto en '.$tabla.'.'.$campo);
                    }
                    $argumentos = $esJson ? ', '.$this->camposJson($db).', '.(in_array($tabla.'.'.$campo, config('mayusculas.listas_json', []), true) ? 'true' : 'false') : '';
                    $funcion = $esJson ? 'hme_json_mayusculas' : 'hme_texto_mayusculas';
                    $entrada = $columna.($esJson ? '::jsonb' : '');
                    $expresion = $esquema.'.'.$funcion.'('.$entrada.$argumentos.')';
                    $asignaciones[] = $columna.' = '.$expresion.($esJson ? '::'.$tipo : '');
                    $condiciones[] = $entrada.' IS DISTINCT FROM '.$expresion;
                    $camposNuevos[] = 'NEW.'.$columna.' := '.$esquema.'.'.$funcion.'(NEW.'.$entrada.$argumentos.')'.($esJson ? '::'.$tipo : '').';';
                }
                $nombre = $esquema.'.'.$this->identificador($tabla);
                $donde = implode(' OR ', $condiciones);
                if ($aplicar) {
                    $funcionTrigger = $esquema.'.'.$this->identificador('hme_mayusculas_'.$tabla);
                    $db->unprepared('CREATE OR REPLACE FUNCTION '.$funcionTrigger.'() RETURNS trigger LANGUAGE plpgsql AS $normalizar$ BEGIN '.implode(' ', $camposNuevos).' RETURN NEW; END; $normalizar$');
                    $db->unprepared('DROP TRIGGER IF EXISTS hme_textos_mayusculas ON '.$nombre);
                    $db->unprepared('CREATE TRIGGER hme_textos_mayusculas BEFORE INSERT OR UPDATE ON '.$nombre.' FOR EACH ROW EXECUTE FUNCTION '.$funcionTrigger.'()');
                    $huellaAntes = $this->huellaProtegida($db, $nombre, array_unique([...($textos[$tabla] ?? []), ...($json[$tabla] ?? [])]));
                    $cantidad = $db->affectingStatement('UPDATE '.$nombre.' SET '.implode(', ', $asignaciones).' WHERE '.$donde);
                    if ($huellaAntes !== $this->huellaProtegida($db, $nombre, array_unique([...($textos[$tabla] ?? []), ...($json[$tabla] ?? [])]))) {
                        throw new InvalidArgumentException('Se modificaron campos protegidos en '.$tabla);
                    }
                } else {
                    $cantidad = (int) $db->scalar('SELECT count(*) FROM '.$nombre.' WHERE '.$donde);
                }
                $resultados[] = [$tabla, $cantidad];
            }
            if ($aplicar) {
                $db->commit();
            } else {
                $db->rollBack();
            }
        } catch (Throwable $error) {
            $db->rollBack();
            $this->error('No se aplico ningun cambio. Revise el esquema o posibles conflictos de unicidad. Codigo: '.$error->getCode());
            if ($this->getOutput()->isVerbose()) {
                $this->error($error->getMessage());
            }

            return self::FAILURE;
        }
        $this->table(['Tabla', $aplicar ? 'Filas corregidas' : 'Filas pendientes'], $resultados);
        $this->info($aplicar ? 'Registros corregidos. Las futuras escrituras se normalizan en la base de datos.' : 'Vista previa: no se modificaron registros ni se instalaron reglas. Use --aplicar para ejecutar.');

        return self::SUCCESS;
    }

    private function identificador(string $nombre): string
    {
        if (! preg_match('/^[a-z_][a-z0-9_]{0,62}$/D', $nombre)) {
            throw new InvalidArgumentException('Identificador no permitido.');
        }

        return '"'.$nombre.'"';
    }

    private function camposJson(Connection $db): string
    {
        return 'ARRAY['.implode(', ', array_map(fn (string $campo): string => $db->getPdo()->quote($campo), config('mayusculas.campos_json', []))).']::text[]';
    }

    /** @param array<int, string> $campos */
    private function huellaProtegida(Connection $db, string $tabla, array $campos): string
    {
        $excluir = 'ARRAY['.implode(', ', array_map(fn (string $campo): string => $db->getPdo()->quote($campo), $campos)).']::text[]';

        return $db->scalar("SELECT md5(COALESCE(string_agg(huella, '' ORDER BY huella), '')) FROM (SELECT md5((to_jsonb(fila) - ".$excluir.')::text) AS huella FROM '.$tabla.' AS fila) AS protegidos');
    }

    private function crearFunciones(Connection $db, string $esquema): void
    {
        $db->unprepared(str_replace('__ESQUEMA__', $esquema, <<<'SQL'
CREATE OR REPLACE FUNCTION __ESQUEMA__.hme_texto_mayusculas(valor text)
RETURNS text LANGUAGE plpgsql IMMUTABLE STRICT SET search_path = pg_catalog AS $texto$
DECLARE restante text := valor; resultado text := ''; enlace text[]; posicion integer;
BEGIN
    FOR enlace IN SELECT regexp_matches(valor, '(https?://[^[:space:]]+|[[:alnum:]._%+-]+@[[:alnum:].-]+[.][[:alpha:]]{2,})', 'gi') LOOP
        posicion := strpos(restante, enlace[1]);
        resultado := resultado || upper(substr(restante, 1, posicion - 1)) || enlace[1];
        restante := substr(restante, posicion + char_length(enlace[1]));
    END LOOP;
    RETURN resultado || upper(restante);
END;
$texto$;

CREATE OR REPLACE FUNCTION __ESQUEMA__.hme_json_mayusculas(valor jsonb, campos text[], activo boolean DEFAULT false)
RETURNS jsonb LANGUAGE plpgsql IMMUTABLE STRICT SET search_path = pg_catalog AS $json$
DECLARE resultado jsonb; elemento record; item jsonb; sistema record; revision jsonb; contenido jsonb; revisado jsonb;
BEGIN
    IF jsonb_typeof(valor) = 'object' THEN
        resultado := '{}'::jsonb;
        FOR elemento IN SELECT key, value FROM jsonb_each(valor) LOOP
            IF elemento.key = 'revision' AND jsonb_typeof(elemento.value) = 'object' THEN
                revision := '{}'::jsonb;
                FOR sistema IN SELECT key, value FROM jsonb_each(elemento.value) LOOP
                    revisado := sistema.value;
                    IF jsonb_typeof(sistema.value) = 'string' THEN
                        BEGIN
                            contenido := (sistema.value #>> '{}')::jsonb;
                            IF jsonb_typeof(contenido) = 'object' THEN
                                revisado := to_jsonb(__ESQUEMA__.hme_json_mayusculas(contenido, campos, false)::text);
                            END IF;
                        EXCEPTION WHEN invalid_text_representation THEN
                            IF NOT (sistema.value #>> '{}') = ANY(ARRAY['Negativo','Normal','Estable','Con dolor','Alteración observada','No evaluable','Otro']) THEN
                                revisado := to_jsonb(__ESQUEMA__.hme_texto_mayusculas(sistema.value #>> '{}'));
                            END IF;
                        END;
                    ELSE
                        revisado := __ESQUEMA__.hme_json_mayusculas(sistema.value, campos, false);
                    END IF;
                    revision := revision || jsonb_build_object(sistema.key, revisado);
                END LOOP;
                resultado := resultado || jsonb_build_object(elemento.key, revision);
            ELSIF elemento.key = ANY(ARRAY['documentos','archivos','archivo','adjuntos','informe','firma','firmas','metadatos','pagos','mediciones']) THEN
                resultado := resultado || jsonb_build_object(elemento.key, elemento.value);
            ELSE
                resultado := resultado || jsonb_build_object(elemento.key, __ESQUEMA__.hme_json_mayusculas(elemento.value, campos, elemento.key = ANY(campos)));
            END IF;
        END LOOP;
        RETURN resultado;
    ELSIF jsonb_typeof(valor) = 'array' THEN
        resultado := '[]'::jsonb;
        FOR item IN SELECT value FROM jsonb_array_elements(valor) LOOP
            resultado := resultado || jsonb_build_array(__ESQUEMA__.hme_json_mayusculas(item, campos, activo));
        END LOOP;
        RETURN resultado;
    ELSIF jsonb_typeof(valor) = 'string' AND activo THEN
        RETURN to_jsonb(__ESQUEMA__.hme_texto_mayusculas(valor #>> '{}'));
    END IF;
    RETURN valor;
END;
$json$;
SQL));
    }
}
