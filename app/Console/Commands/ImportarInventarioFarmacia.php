<?php

namespace App\Console\Commands;

use App\Flows\Autenticacion\AccesoCompartido;
use App\Flows\Farmacia\CamposOpcionalesMedicamento;
use App\Flows\Farmacia\LeerInventarioFarmacia;
use App\Flows\Farmacia\PrepararMedicamentoExcel;
use App\Flows\Farmacia\RegistrarMedicamento;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

#[Signature('farmacia:importar-inventario {archivo} {--sucursal=HOSPITAL} {--usuario=farmacia} {--producto= : Nombre comercial exacto que se importará} {--agrupar-lotes : Agrega lotes nuevos a la misma presentación existente} {--registrar : Guarda las filas válidas; sin esta opción solo analiza} {--reporte= : Archivo JSON de resultados}')]
#[Description('Importa el inventario Excel mediante el mismo registro de medicamentos del formulario')]
class ImportarInventarioFarmacia extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(LeerInventarioFarmacia $lector, PrepararMedicamentoExcel $preparador, RegistrarMedicamento $registro, AccesoCompartido $acceso): int
    {
        $ruta = (string) $this->argument('archivo');
        if (! is_file($ruta)) {
            $this->error('No existe el archivo Excel.');

            return self::FAILURE;
        }
        $db = $acceso->conexion();
        $almacenes = $db->table('almacenes_inventario as a')->join('sucursales_inventario as s', 's.id', '=', 'a.sucursal_id')
            ->where('a.activo', true)->where('s.activo', true)
            ->whereRaw('UPPER(TRIM(a.nombre)) IN (?, ?)', ['FARMACIA', 'ALMACEN DE FARMACIA'])
            ->whereRaw('UPPER(TRIM(s.nombre)) = ?', [Str::upper(trim((string) $this->option('sucursal')))])
            ->get(['a.id', 'a.nombre', 's.id as sucursal_id', 's.nombre as sucursal']);
        if ($almacenes->count() !== 1) {
            $this->error('Debe existir un único almacén activo Farmacia en la sucursal.');

            return self::FAILURE;
        }
        $almacen = $almacenes->first();
        $usuario = $db->table('usuarios_sistema')->where('usuario', $this->option('usuario'))->first();
        if (! $usuario || ! $acceso->permitido($usuario) || (! $acceso->esAdministrador($usuario->id) && ! $acceso->soloAlmacenFarmacia($usuario->id))) {
            $this->error('Indica una cuenta activa autorizada para registrar medicamentos.');

            return self::FAILURE;
        }
        if (! $acceso->esAdministrador($usuario->id) && (! $db->table('almacen_usuario')->where('usuario_id', $usuario->id)->where('almacen_id', $almacen->id)->exists()
            || ! $db->table('sucursal_usuario')->where('usuario_id', $usuario->id)->where('sucursal_id', $almacen->sucursal_id)->exists())) {
            $this->error('La cuenta no tiene asignado el almacén de destino.');

            return self::FAILURE;
        }
        $this->info($almacen->sucursal.' → '.$almacen->nombre.'; responsable: '.$usuario->usuario);
        $huellaArchivo = hash_file('sha256', $ruta);
        $resultados = [];
        foreach ($lector->filas($ruta) as $numero => $fila) {
            if ($this->option('producto') && Str::upper(Str::squish($fila['D'])) !== Str::upper(Str::squish((string) $this->option('producto')))) {
                continue;
            }
            $resultado = ['fila' => $numero, 'nombre' => $fila['D'], 'origen' => $fila];
            try {
                $datos = $preparador->preparar($fila, (int) $almacen->id);
                $datos['solicitud'] = (string) Uuid::uuid5(Uuid::NAMESPACE_URL, 'farmacia:'.$almacen->id.':'.$huellaArchivo.':'.$numero);
                $existente = $db->table('ingresos_stock')->where('solicitud_id', $datos['solicitud'])->value('id');
                if ($existente) {
                    if ($this->option('registrar') && $datos['barras'] === null) {
                        $item = $db->table('detalles_ingreso_stock as d')->join('lotes_items as l', 'l.id', '=', 'd.lote_id')
                            ->join('items_inventario as i', 'i.id', '=', 'l.item_id')->where('d.ingreso_id', $existente)
                            ->first(['i.id', 'i.codigo_barras']);
                        if ($item && $item->codigo_barras !== null && CamposOpcionalesMedicamento::barras($item->codigo_barras) === null) {
                            $db->table('items_inventario')->where('id', $item->id)->where('codigo_barras', $item->codigo_barras)->update(['codigo_barras' => null, 'updated_at' => now()]);
                        }
                    }
                    $resultado += ['estado' => 'existente', 'ingreso_id' => $existente];
                } elseif (! $this->option('registrar')) {
                    $resultado += ['estado' => 'preparado', 'datos' => $datos];
                } else {
                    $id = $db->transaction(function () use ($db, $datos, $usuario, $registro, $almacen): int {
                        foreach (['presentacion_nombre' => ['unidades_inventario', 'presentacion'], 'familia_nombre' => ['clasificaciones_inventario', 'familia']] as $campo => [$tabla, $destino]) {
                            $nombre = $datos[$campo];
                            if (mb_strlen($nombre) > 100) {
                                throw new RuntimeException('El catálogo '.$campo.' supera 100 caracteres.');
                            }
                            $clave = Str::upper(Str::ascii($nombre));
                            $db->table($tabla)->insertOrIgnore(['id' => (string) Str::uuid(), 'nombre' => $nombre, 'clave' => $clave, 'activo' => true, 'created_at' => now(), 'updated_at' => now()]);
                            $catalogo = $db->table($tabla)->where(fn ($q) => $q->where('clave', $clave)->orWhereRaw('UPPER(TRIM(nombre)) = ?', [Str::upper($nombre)]))->first();
                            if (! $catalogo || ! $catalogo->activo) {
                                throw new RuntimeException('El catálogo no está activo: '.$nombre);
                            }
                            if ($destino === 'presentacion') {
                                $datos['presentacion'] = $catalogo->id;
                            } else {
                                foreach ($datos['componentes'] as &$componente) {
                                    $componente['familia'] = $catalogo->id;
                                }
                                unset($componente);
                            }
                        }

                        return $registro->registrar($datos, $usuario->id, [(int) $almacen->id], (bool) $this->option('agrupar-lotes'));
                    }, 3);
                    $resultado += ['estado' => 'registrado', 'ingreso_id' => $id, 'lotes' => count($datos['lotes']), 'componentes' => count($datos['componentes'])];
                }
            } catch (ValidationException $error) {
                $resultado += ['estado' => 'pendiente', 'motivo' => implode(' ', array_merge(...array_values($error->errors())))];
            } catch (RuntimeException|HttpException $error) {
                $resultado += ['estado' => 'pendiente', 'motivo' => $error->getMessage()];
            }
            $resultados[] = $resultado;
        }
        if ($this->option('reporte')) {
            if (file_put_contents((string) $this->option('reporte'), json_encode(['archivo' => basename($ruta), 'sha256' => $huellaArchivo, 'almacen_id' => $almacen->id, 'resultados' => $resultados], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) === false) {
                throw new RuntimeException('No se pudo guardar el resultado de la carga.');
            }
        }
        foreach (collect($resultados)->countBy('estado') as $estado => $cantidad) {
            $this->info($estado.': '.$cantidad);
        }
        foreach (collect($resultados)->where('estado', 'pendiente')->countBy('motivo') as $motivo => $cantidad) {
            $this->warn($cantidad.' × '.$motivo);
        }
        if ($this->option('producto')) {
            $existencias = $db->table('items_inventario as i')->join('lotes_items as l', 'l.item_id', '=', 'i.id')
                ->join('existencias_lote as e', 'e.lote_id', '=', 'l.id')->where('e.almacen_id', $almacen->id)
                ->whereRaw('UPPER(TRIM(i.nombre_comercial)) = ?', [Str::upper(Str::squish((string) $this->option('producto')))])
                ->orderBy('i.id')->orderBy('l.id')->get(['i.id', 'i.nombre_comercial', 'i.codigo_barras', 'l.numero', 'l.vencimiento', 'e.cantidad']);
            $this->table(['Ítem', 'Medicamento', 'Barras', 'Lote', 'Vencimiento', 'Cantidad'], $existencias->map(fn (object $fila): array => (array) $fila)->all());
        }

        return self::SUCCESS;
    }
}
